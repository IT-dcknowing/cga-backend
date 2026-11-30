<?php

use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Support\Config\SettingsService;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\BankingPieceTypeSeeder;

/*
 * « Ma bancabilité » (06-IMPLEMENTATION-PLAN étape 10.2, F-BNK-07, APPFLOW §5, RG-BNK-01) : sans accord en cours, le
 * texte et « Donner mon accord » (accès principal seulement) ; avec accord, score, pièces et demandes ; retrait.
 */

beforeEach(function () {
    $this->travelTo('2026-11-28 10:00:00');
    $this->seed(BankingPieceTypeSeeder::class);
    $this->cga = Organization::factory()->create(['banking_enabled' => true]);
    $this->member = Member::factory()->active()->create(['organization_id' => $this->cga->id]);
    $this->owner = Membership::factory()->role(Role::MemberOwner)->create(['organization_id' => $this->cga->id, 'member_id' => $this->member->id]);
    $this->secondary = Membership::factory()->role(Role::MemberUser)->create(['organization_id' => $this->cga->id, 'member_id' => $this->member->id]);
});

it('F-BNK-07 · sans accord : texte explicatif et « Donner mon accord » pour l\'accès principal, rien d\'autre', function () {
    BankingScore::factory()->create(['member_id' => $this->member->id]);

    inSpace($this->owner)->getJson('/api/v1/member/banking')->assertOk()
        ->assertJsonPath('data.consent_active', false)
        ->assertJsonPath('data.consent', null)
        ->assertJsonPath('data.consent_text', app(SettingsService::class)->get('banking.consent_text'))
        ->assertJsonPath('data.score', null)
        ->assertJsonPath('data.pieces', [])
        ->assertJsonPath('data.requests', [])
        ->assertJsonPath('data.can', ['give_consent' => true, 'withdraw_consent' => false]);
    inSpace($this->secondary)->getJson('/api/v1/member/banking')->assertOk()->assertJsonPath('data.can.give_consent', false);
});

it('RG-BNK-01 · l\'accès principal donne son accord en ligne (case cochée) : auteur, texte ; puis voit son dossier', function () {
    inSpace($this->owner)->postJson('/api/v1/member/banking/consent', [])->assertUnprocessable()->assertJsonValidationErrors('accepted');
    inSpace($this->owner)->postJson('/api/v1/member/banking/consent', ['accepted' => false])->assertUnprocessable();

    inSpace($this->owner)->postJson('/api/v1/member/banking/consent', ['accepted' => true])->assertCreated()
        ->assertJsonPath('data.consent_active', true)
        ->assertJsonPath('data.consent.method', 'online')
        ->assertJsonPath('data.consent.given_by', $this->owner->user->fullName())
        ->assertJsonPath('data.consent.proof', null)
        ->assertJsonCount(13, 'data.pieces')
        ->assertJsonPath('data.pieces.0.file', null)
        ->assertJsonPath('data.can.withdraw_consent', true);

    $consent = Tenancy::bypass(fn () => BankingConsent::query()->sole(), 'Test.');
    expect($consent->given_by_user_id)->toBe($this->owner->user_id)->and($consent->recorded_by_user_id)->toBe($this->owner->user_id);
    $this->assertDatabaseHas('activity_logs', ['action' => 'member.banking.consent', 'user_id' => $this->owner->user_id]);

    inSpace($this->owner)->postJson('/api/v1/member/banking/consent', ['accepted' => true])->assertConflict()->assertJsonPath('code', 'banking_consent_exists');
});

it('F-BNK-07 · avec accord : score, pièces et demandes ; retrait : le dossier n\'est plus montré', function () {
    BankingConsent::factory()->create(['member_id' => $this->member->id]);
    BankingScore::factory()->create(['member_id' => $this->member->id, 'score' => 81]);
    FinancingRequest::factory()->create(['member_id' => $this->member->id]);

    inSpace($this->secondary)->getJson('/api/v1/member/banking')->assertOk()
        ->assertJsonPath('data.score.score', 81)
        ->assertJsonCount(1, 'data.requests')
        ->assertJsonPath('data.dossier_status', 'incomplete')
        ->assertJsonPath('data.can', ['give_consent' => false, 'withdraw_consent' => false]);

    inSpace($this->owner)->deleteJson('/api/v1/member/banking/consent')->assertOk()
        ->assertJsonPath('data.consent_active', false)
        ->assertJsonPath('data.frozen', true)
        ->assertJsonPath('data.score', null)
        ->assertJsonPath('data.can.give_consent', true);
    inSpace($this->owner)->deleteJson('/api/v1/member/banking/consent')->assertConflict()->assertJsonPath('code', 'banking_consent_missing');
});

it('RG-ROLE-04 · consentement réservé à l\'accès principal (403 pour l\'accès secondaire) ; agents exclus des routes adhérent', function () {
    inSpace($this->secondary)->postJson('/api/v1/member/banking/consent', ['accepted' => true])->assertForbidden();
    inSpace($this->secondary)->deleteJson('/api/v1/member/banking/consent')->assertForbidden();
    inSpace(Membership::factory()->role(Role::CgaManager)->create(['organization_id' => $this->cga->id]))->getJson('/api/v1/member/banking')->assertForbidden();
});

it('RG-BNK-00 · « Ma bancabilité » n\'existe pas (404) quand le module n\'est pas activé pour le CGA', function () {
    $this->cga->banking_enabled = false;
    $this->cga->save();

    inSpace($this->owner)->getJson('/api/v1/member/banking')->assertNotFound();
    inSpace($this->owner)->postJson('/api/v1/member/banking/consent', ['accepted' => true])->assertNotFound();
});
