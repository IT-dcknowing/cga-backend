<?php

use App\Domain\Members\Enums\MemberStatus;
use App\Domain\Members\Enums\Portfolio;
use App\Domain\Members\Models\Member;
use App\Domain\Members\Support\EnrolmentAgreement;
use App\Domain\Organizations\Enums\AgreementStatus;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Support\Http\Exceptions\BusinessRuleException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;

/*
 * Agrément du centre et portefeuille CGA (RG-ORG-03) : tant que l'agrément n'est pas accordé (en cours ou
 * retiré), le centre n'inscrit, ne valide, ne bascule ni n'importe aucun adhérent au portefeuille CGA ; le
 * portefeuille Cabinet reste ouvert. Le contrôle est fait par le serveur, quel que soit l'écran.
 */

beforeEach(function () {
    Storage::fake();
});

/**
 * Gérant d'un CGA dont l'agrément a le statut donné.
 */
function agreementManager(AgreementStatus $status, Role $role = Role::CgaManager): Membership
{
    $granted = $status === AgreementStatus::Granted;

    return Membership::factory()->role($role)->create([
        'organization_id' => Organization::factory()->create([
            'agreement_status' => $status,
            'agreement_number' => $granted ? 'AGR-2020-001' : null,
            'agreement_date' => $granted ? '2020-01-15' : null,
            'numbering_abbreviation' => strtoupper(fake()->unique()->lexify('???')),
        ])->id,
    ]);
}

/**
 * Saisie minimale d'une inscription (F-ADH-02).
 *
 * @return array<string, mixed>
 */
function agreementForm(array $overrides = []): array
{
    return [
        'portfolio' => 'cga', 'entity_type' => 'company', 'company_name' => 'Ets Agrément', 'legal_form' => 'SARL',
        'ncc' => fake()->unique()->numerify('#######').'K', 'regime' => 'TEE', 'main_activity' => 'Commerce de détail', 'phone' => '07 07 07 07 07',
        ...$overrides,
    ];
}

it('RG-ORG-03 refuse l\'inscription au portefeuille CGA d\'un centre à l\'agrément en cours ou retiré (409), sans rien créer', function (AgreementStatus $status) {
    $manager = agreementManager($status);

    inSpace($manager)->postJson('/api/v1/cga/members', agreementForm())
        ->assertStatus(409)
        ->assertJsonPath('code', 'agreement_not_granted')
        ->assertJsonPath('message', __('errors.agreement_not_granted'));

    expect(Member::query()->withoutGlobalScopes()->where('organization_id', $manager->organization_id)->exists())->toBeFalse();
})->with([
    'agrément en cours' => [AgreementStatus::Pending],
    'agrément retiré' => [AgreementStatus::Withdrawn],
]);

it('RG-ORG-03 laisse inscrire un client du portefeuille Cabinet sans agrément', function () {
    $manager = agreementManager(AgreementStatus::Pending);

    inSpace($manager)->postJson('/api/v1/cga/members', agreementForm(['portfolio' => 'cabinet', 'regime' => 'RSI']))
        ->assertCreated()
        ->assertJsonPath('data.portfolio', 'cabinet')
        ->assertJsonPath('data.status', 'draft');
});

it('RG-ORG-03 inscrit au portefeuille CGA dès que l\'agrément est accordé', function () {
    $manager = agreementManager(AgreementStatus::Granted);

    inSpace($manager)->postJson('/api/v1/cga/members', agreementForm())
        ->assertCreated()
        ->assertJsonPath('data.portfolio', 'cga');
});

it('RG-ORG-03 refuse de valider une adhésion au portefeuille CGA sans agrément, avant toute autre vérification', function () {
    $manager = agreementManager(AgreementStatus::Pending);
    $draft = Member::factory()->create(['organization_id' => $manager->organization_id]);

    inSpace($manager)->postJson("/api/v1/cga/members/{$draft->id}/validate", ['exclusivity_confirmed' => true])
        ->assertStatus(409)
        ->assertJsonPath('code', 'agreement_not_granted');

    expect(Member::query()->withoutGlobalScopes()->findOrFail($draft->id))
        ->status->toBe(MemberStatus::Draft)
        ->membership_number->toBeNull();
});

it('RG-ORG-03 n\'empêche pas la validation d\'un client du Cabinet sans agrément : seul le portefeuille CGA en dépend', function () {
    $manager = agreementManager(AgreementStatus::Pending);
    $draft = Member::factory()->cabinet()->create(['organization_id' => $manager->organization_id]);

    // Le dossier est incomplet : le refus porte sur ce qui manque, pas sur l'agrément.
    inSpace($manager)->postJson("/api/v1/cga/members/{$draft->id}/validate", ['exclusivity_confirmed' => true])
        ->assertStatus(409)
        ->assertJsonPath('code', 'membership_incomplete');
});

it('RG-ORG-03 refuse la bascule d\'un client du Cabinet vers le portefeuille CGA sans agrément ; l\'action disparaît du dossier', function () {
    $manager = agreementManager(AgreementStatus::Pending);
    $client = Member::factory()->active()->cabinet()->create([
        'organization_id' => $manager->organization_id, 'membership_number' => null, 'client_number' => 'CAB-DCK-00001', 'cga_contract_signed_on' => null,
    ]);

    inSpace($manager)->getJson("/api/v1/cga/members/{$client->id}")->assertOk()->assertJsonPath('data.can.move_to_cga', false);
    inSpace($manager)->postJson("/api/v1/cga/members/{$client->id}/portfolio/cga", [
        'cga_contract_signed_on' => '2026-09-01', 'cga_contract_confirmed' => '1',
        'entry_fee_payment' => ['amount' => 29_500, 'paid_on' => '2026-09-01', 'method' => 'cash'],
    ])->assertStatus(409)->assertJsonPath('code', 'agreement_not_granted');

    expect(Member::query()->withoutGlobalScopes()->findOrFail($client->id)->portfolio)->toBe(Portfolio::Cabinet);

    // Agrément accordé : la bascule est de nouveau proposée.
    Organization::query()->whereKey($manager->organization_id)->update(['agreement_status' => AgreementStatus::Granted, 'agreement_number' => 'AGR-2026-009', 'agreement_date' => '2026-11-30']);
    inSpace($manager)->getJson("/api/v1/cga/members/{$client->id}")->assertOk()->assertJsonPath('data.can.move_to_cga', true);
});

it('RG-ORG-03 EnrolmentAgreement : accordé, en cours, retiré', function () {
    $agreement = app(EnrolmentAgreement::class);
    $granted = agreementManager(AgreementStatus::Granted);
    $pending = agreementManager(AgreementStatus::Pending);

    expect($agreement->granted($granted->organization_id))->toBeTrue()
        ->and($agreement->granted($pending->organization_id))->toBeFalse()
        ->and($agreement->granted(agreementManager(AgreementStatus::Withdrawn)->organization_id))->toBeFalse();

    $agreement->assertGranted($granted->organization_id);
    expect(fn () => app(TenantContext::class)->runAs($pending, fn () => $agreement->assertGranted($pending->organization_id)))
        ->toThrow(BusinessRuleException::class, __('errors.agreement_not_granted'));
});
