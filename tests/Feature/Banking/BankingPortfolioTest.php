<?php

use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Banking\Enums\Grade;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingPiece;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Members\Enums\Portfolio;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\UserPermissionOverride;
use App\Support\Tenancy\TenantContext;

/*
 * Portefeuille bancaire du centre (06-IMPLEMENTATION-PLAN étape 10.2, APPFLOW §4.4) : dossiers qui ont eu un
 * consentement, dernier score et note, pièces obligatoires disponibles, état du dossier, demandes en cours ;
 * recherche, filtres et tri en liste blanche ; portefeuille Cabinet réservé (RG-PTF-02) ; cloisonnement.
 */

function bfMember(Organization $cga, string $name, array $attributes = []): Member
{
    $member = Member::factory()->active()->create(['organization_id' => $cga->id, 'company_name' => $name, ...$attributes]);
    BankingConsent::factory()->create(['member_id' => $member->id]);

    return $member;
}

beforeEach(function () {
    $this->travelTo('2026-11-28 10:00:00');
    $this->cga = Organization::factory()->create(['banking_enabled' => true]);
    $this->manager = Membership::factory()->role(Role::CgaManager)->create(['organization_id' => $this->cga->id]);
    $this->type = BankingPieceType::factory()->create(['code' => 'piece_unique']);
    BankingPieceType::factory()->create(['code' => 'piece_facultative', 'mandatory' => false]);

    $this->alpha = bfMember($this->cga, 'ALPHA COMMERCE', ['ncc' => '1111111A']);
    BankingScore::factory()->create(['member_id' => $this->alpha->id, 'score' => 40, 'grade' => Grade::C, 'computed_at' => '2026-10-01 09:00:00']);
    BankingScore::factory()->create(['member_id' => $this->alpha->id, 'score' => 88, 'grade' => Grade::A, 'computed_at' => '2026-11-20 09:00:00']);
    BankingPiece::factory()->create(['member_id' => $this->alpha->id, 'piece_type_id' => $this->type->id]);
    FinancingRequest::factory()->create(['member_id' => $this->alpha->id]);
    FinancingRequest::factory()->create(['member_id' => $this->alpha->id, 'status' => FinancingStatus::Submitted]);
    FinancingRequest::factory()->create(['member_id' => $this->alpha->id, 'status' => FinancingStatus::Rejected]);

    $this->beta = bfMember($this->cga, 'BÉTA SERVICES');
    BankingScore::factory()->create(['member_id' => $this->beta->id, 'score' => 70, 'grade' => Grade::B]);
    BankingConsent::query()->withoutGlobalScopes()->where('member_id', $this->beta->id)->update(['withdrawn_at' => now(), 'withdrawn_by_user_id' => $this->manager->user_id]);

    $this->gamma = bfMember($this->cga, 'GAMMA CABINET', ['portfolio' => Portfolio::Cabinet]);
    // Dossier sans consentement : hors du portefeuille bancaire ; dossier d'un autre CGA : invisible.
    Member::factory()->active()->create(['organization_id' => $this->cga->id, 'company_name' => 'DELTA SANS ACCORD']);
    bfMember(Organization::factory()->create(['banking_enabled' => true]), 'EPSILON AILLEURS');
});

it('liste les dossiers qui ont eu un consentement, avec dernier score, note, pièces, état et demandes en cours', function () {
    $response = inSpace($this->manager)->getJson('/api/v1/cga/banking')->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.0.member.company_name', 'ALPHA COMMERCE');
    $rows = collect($response->json('data'))->keyBy('member.company_name');

    expect($rows->keys()->all())->toBe(['ALPHA COMMERCE', 'BÉTA SERVICES', 'GAMMA CABINET'])
        ->and($rows['ALPHA COMMERCE'])->toMatchArray([
            'consent_active' => true, 'score' => 88, 'grade' => 'A', 'computed_at' => '2026-11-20T09:00:00Z',
            'pieces' => ['available' => 1, 'required' => 1], 'dossier_status' => 'complete', 'dossier_status_label' => 'Complet', 'open_requests' => 2,
        ])
        ->and($rows['BÉTA SERVICES'])->toMatchArray(['consent_active' => false, 'score' => 70, 'grade' => 'B', 'dossier_status' => 'incomplete', 'open_requests' => 0])
        ->and($rows['GAMMA CABINET'])->toMatchArray(['score' => null, 'grade' => null, 'computed_at' => null]);
});

it('cherche sans accent par raison sociale ou par NCC, filtre par note et par consentement', function () {
    $names = fn (string $query): array => collect(inSpace($this->manager)->getJson('/api/v1/cga/banking?'.$query)->assertOk()->json('data'))->pluck('member.company_name')->all();

    expect($names('filter[search]=beta'))->toBe(['BÉTA SERVICES'])
        ->and($names('filter[search]=1111111A'))->toBe(['ALPHA COMMERCE'])
        ->and($names('filter[grade]=A'))->toBe(['ALPHA COMMERCE'])
        ->and($names('filter[grade]=C'))->toBe([])
        ->and($names('filter[consent]=withdrawn'))->toBe(['BÉTA SERVICES'])
        ->and($names('filter[consent]=active'))->toBe(['ALPHA COMMERCE', 'GAMMA CABINET'])
        ->and($names('sort=-score'))->toBe(['ALPHA COMMERCE', 'BÉTA SERVICES', 'GAMMA CABINET'])
        ->and($names('sort=-company_name&per_page=2'))->toBe(['GAMMA CABINET', 'BÉTA SERVICES']);
});

it('refuse un tri ou un filtre hors liste blanche (422)', function () {
    inSpace($this->manager)->getJson('/api/v1/cga/banking?sort=ncc&filter[grade]=Z&filter[consent]=jamais&per_page=100000')
        ->assertUnprocessable()->assertJsonValidationErrors(['sort', 'filter.grade', 'filter.consent', 'per_page']);
});

it('RG-PTF-02 · le portefeuille Cabinet n\'est montré qu\'avec members.cabinet.view', function () {
    app(TenantContext::class)->set($this->manager);
    $override = new UserPermissionOverride;
    $override->membership_id = $this->manager->id;
    $override->permission = 'members.cabinet.view';
    $override->granted = false;
    $override->updated_by = $this->manager->user_id;
    $override->save();
    app(TenantContext::class)->clear();

    $names = collect(inSpace($this->manager)->getJson('/api/v1/cga/banking')->assertOk()->json('data'))->pluck('member.company_name')->all();
    expect($names)->toBe(['ALPHA COMMERCE', 'BÉTA SERVICES']);
});

it('réservé à banking.manage (403) ; invisible si le module est désactivé (404)', function () {
    inSpace(Membership::factory()->role(Role::CgaSecretary)->create(['organization_id' => $this->cga->id]))->getJson('/api/v1/cga/banking')->assertForbidden();
    inSpace(Membership::factory()->role(Role::MemberOwner)->create(['organization_id' => $this->cga->id, 'member_id' => $this->alpha->id]))->getJson('/api/v1/cga/banking')->assertForbidden();

    $this->cga->banking_enabled = false;
    $this->cga->save();
    inSpace($this->manager)->getJson('/api/v1/cga/banking')->assertNotFound();
});
