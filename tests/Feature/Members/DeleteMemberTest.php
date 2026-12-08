<?php

use App\Domain\Audit\Models\ActivityLog;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Documents\Enums\DocumentStatus;
use App\Domain\Documents\Enums\DocumentType;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Members\Enums\MemberStatus;
use App\Domain\Members\Enums\RadiationStatus;
use App\Domain\Members\Models\Member;
use App\Domain\Members\Models\Radiation;
use App\Domain\Payments\Actions\SyncEntryFee;
use App\Domain\Payments\Enums\ChargeStatus;
use App\Domain\Payments\Models\MemberCharge;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\UserPermissionOverride;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * « Supprimer l'adhérent » (décision 0026) : DELETE /api/v1/cga/members/{member}. Un dossier de tout statut,
 * quel que soit son historique, est supprimé logiquement par le gérant (droit members.delete), avec un motif ;
 * ses accès en ligne sont désactivés et son droit d'adhésion non payé annulé. Un brouillon reste supprimable
 * par ceux qui modifient le dossier (RG-ADH-01).
 */

function deletingAgent(Role $role = Role::CgaManager, ?string $organizationId = null): Membership
{
    return Membership::factory()->role($role)->create($organizationId === null ? [] : ['organization_id' => $organizationId]);
}

/** Habilitation propre à un agent (RG-ROLE-07) : accorde ou retire members.delete. */
function withMembersDelete(Membership $agent, bool $granted): Membership
{
    app(TenantContext::class)->runAs($agent, function () use ($agent, $granted): void {
        $override = new UserPermissionOverride;
        $override->membership_id = $agent->id;
        $override->permission = 'members.delete';
        $override->granted = $granted;
        $override->updated_by = $agent->user_id;
        $override->save();
    });

    return $agent;
}

/**
 * @param  array<string, mixed>  $body
 */
function deleteMember(Membership $agent, Member $member, array $body = ['reason' => 'Dossier ouvert par erreur']): TestResponse
{
    return inSpace($agent)->deleteJson("/api/v1/cga/members/{$member->id}", $body);
}

function trashedMember(Membership $agent, Member $member): ?Member
{
    return app(TenantContext::class)->runAs($agent, fn (): ?Member => Member::withTrashed()->find($member->id));
}

it('décision 0026 · le gérant supprime un adhérent actif avec un motif : il quitte la liste et la fiche, motif au journal', function () {
    $manager = deletingAgent();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id, 'company_name' => 'SOFTWARE AUDITING']);

    inSpace($manager)->getJson("/api/v1/cga/members/{$member->id}")->assertOk()->assertJsonPath('data.can.delete', true);

    $response = deleteMember($manager, $member, ['reason' => '  Doublon du dossier 2026-DCK-0011  '])->assertNoContent();

    expect(trashedMember($manager, $member)?->deleted_at)->not->toBeNull();
    inSpace($manager)->getJson("/api/v1/cga/members/{$member->id}")->assertNotFound();
    expect(collect(inSpace($manager)->getJson('/api/v1/cga/members?filter[portfolio]=all')->assertOk()->json('data'))->pluck('id'))->not->toContain($member->id);

    $audit = AuditLog::query()->where('event', 'member_deleted')->sole();
    expect($audit->subject_id)->toBe($member->id)
        ->and($audit->context)->toBe(['reason' => 'Doublon du dossier 2026-DCK-0011', 'status' => 'active', 'portfolio' => 'cga']);

    $log = ActivityLog::query()->where('request_id', $response->headers->get('X-Request-Id'))->sole();
    expect($log->action)->toBe('members.destroy')
        ->and($log->result->value)->toBe('success')
        ->and($log->subject_id)->toBe($member->id);
});

it('décision 0026 · tout statut et tout portefeuille : radiation en cours, radié, clos, Cabinet', function (Closure $state) {
    $manager = deletingAgent();
    $member = $state($manager->organization_id);

    deleteMember($manager, $member)->assertNoContent();

    expect(trashedMember($manager, $member)?->trashed())->toBeTrue();
})->with([
    'radiation en cours' => [fn (string $org) => Member::factory()->active()->create(['organization_id' => $org, 'status' => MemberStatus::RadiationPending])],
    'radié' => [fn (string $org) => Member::factory()->active()->create(['organization_id' => $org, 'status' => MemberStatus::Radiated])],
    'clos' => [fn (string $org) => Member::factory()->active()->cabinet()->create(['organization_id' => $org, 'status' => MemberStatus::Closed])],
    'Cabinet actif' => [fn (string $org) => Member::factory()->active()->cabinet()->create(['organization_id' => $org])],
]);

it('décision 0026 · les accès en ligne de l\'adhérent sont désactivés', function () {
    $manager = deletingAgent();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id]);
    $owner = Membership::factory()->role(Role::MemberOwner)->create(['organization_id' => $manager->organization_id, 'member_id' => $member->id]);
    $invited = Membership::factory()->role(Role::MemberUser)->invited()->create(['organization_id' => $manager->organization_id, 'member_id' => $member->id]);

    deleteMember($manager, $member)->assertNoContent();

    expect($owner->refresh()->status)->toBe(MembershipStatus::Disabled)
        ->and($owner->disabled_at)->not->toBeNull()
        ->and($invited->refresh()->status)->toBe(MembershipStatus::Disabled);
});

it('décision 0026 · le droit d\'adhésion non payé est annulé', function () {
    $manager = deletingAgent();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id, 'entry_fee_amount' => 40_000]);
    app(TenantContext::class)->runAs($manager, fn () => app(SyncEntryFee::class)->execute($member));

    deleteMember($manager, $member)->assertNoContent();

    expect(app(TenantContext::class)->runAs($manager, fn () => MemberCharge::query()->where('member_id', $member->id)->sole()->status))->toBe(ChargeStatus::Cancelled);
});

it('décision 0026 · la demande de radiation en attente est annulée avec le motif ; elle ne pourrait plus être validée', function () {
    $manager = deletingAgent();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id, 'status' => MemberStatus::RadiationPending]);
    $radiationId = (string) Str::ulid();
    DB::table('radiations')->insert([
        'id' => $radiationId, 'organization_id' => $manager->organization_id, 'member_id' => $member->id, 'initiator' => 'cga', 'reason' => 'cessation',
        'status' => 'requested', 'effective_date' => now()->addMonth()->toDateString(), 'observation' => 'Cessation', 'requested_by' => $manager->user_id,
        'requested_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    deleteMember($manager, $member, ['reason' => 'Doublon'])->assertNoContent();

    $radiation = app(TenantContext::class)->runAs($manager, fn (): Radiation => Radiation::query()->findOrFail($radiationId));
    expect($radiation->status)->toBe(RadiationStatus::Cancelled)
        ->and($radiation->cancelled_by)->toBe($manager->user_id)
        ->and($radiation->cancel_reason)->toBe('Adhérent supprimé : Doublon');
});

it('décision 0026 · documents en production, en échec et attestation valide annulés ; reçus et contrats conservés', function () {
    $manager = deletingAgent();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id]);
    $document = static fn (DocumentType $type, DocumentStatus $status, array $extra = []): GeneratedDocument => GeneratedDocument::factory()->create(['member_id' => $member->id, 'type' => $type, 'status' => $status, ...$extra]);
    $generating = $document(DocumentType::Receipt, DocumentStatus::Generating, ['issued_at' => null]);
    $failed = $document(DocumentType::MembershipContract, DocumentStatus::Failed, ['issued_at' => null]);
    $certificate = $document(DocumentType::MembershipCertificate, DocumentStatus::Valid, ['valid_until' => now()->addMonths(3)->toDateString()]);
    $expired = $document(DocumentType::MembershipCertificate, DocumentStatus::Valid, ['valid_until' => now()->subDay()->toDateString()]);
    $receipt = $document(DocumentType::Receipt, DocumentStatus::Valid);
    $contract = $document(DocumentType::MembershipContract, DocumentStatus::Valid);

    deleteMember($manager, $member)->assertNoContent();

    $status = fn (GeneratedDocument $stored): GeneratedDocument => app(TenantContext::class)->runAs($manager, fn (): GeneratedDocument => GeneratedDocument::query()->findOrFail($stored->id));
    foreach ([$generating, $failed, $certificate] as $cancelled) {
        expect($status($cancelled))->status->toBe(DocumentStatus::Cancelled)
            ->cancelled_by->toBe($manager->user_id)
            ->cancel_reason->toStartWith('Adhérent supprimé le ');
    }
    foreach ([$expired, $receipt, $contract] as $kept) {
        expect($status($kept)->status)->toBe(DocumentStatus::Valid);
    }
});

it('RG-PTF-02 · le document d\'un dossier Cabinet supprimé reste réservé à qui voit ce portefeuille', function () {
    $manager = deletingAgent();
    $cabinet = Member::factory()->active()->cabinet()->create(['organization_id' => $manager->organization_id]);
    $receipt = GeneratedDocument::factory()->create(['member_id' => $cabinet->id, 'type' => DocumentType::Receipt]);
    $trainer = deletingAgent(Role::CgaTrainer, $manager->organization_id);
    deleteMember($manager, $cabinet)->assertNoContent();

    inSpace($manager)->getJson("/api/v1/cga/documents/{$receipt->id}")->assertOk()->assertJsonPath('data.id', $receipt->id);
    expect(inSpace($trainer)->getJson("/api/v1/cga/documents/{$receipt->id}")->getStatusCode())->toBeIn([403, 404]);
});

it('décision 0026 · motif obligatoire hors brouillon, 1000 caractères au plus', function (array $body) {
    $manager = deletingAgent();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id]);

    deleteMember($manager, $member, $body)->assertUnprocessable()->assertJsonValidationErrors('reason');

    expect(trashedMember($manager, $member)?->trashed())->toBeFalse();
})->with([
    'absent' => [[]],
    'vide' => [['reason' => '   ']],
    'trop long' => [['reason' => str_repeat('a', 1001)]],
    'pas un texte' => [['reason' => ['a']]],
]);

it('RG-ADH-01 · un brouillon se supprime sans motif ; le motif éventuel va au journal', function () {
    $manager = deletingAgent();
    $draft = Member::factory()->create(['organization_id' => $manager->organization_id]);
    $other = Member::factory()->create(['organization_id' => $manager->organization_id]);

    deleteMember($manager, $draft, [])->assertNoContent();
    deleteMember($manager, $other, ['reason' => 'Saisie en double'])->assertNoContent();

    expect(AuditLog::query()->where('event', 'member_deleted')->orderBy('id')->pluck('context')->all())->toBe([
        ['reason' => null, 'status' => 'draft', 'portfolio' => 'cga'],
        ['reason' => 'Saisie en double', 'status' => 'draft', 'portfolio' => 'cga'],
    ]);
});

it('décision 0026 · seul le gérant a le droit par défaut : 403 pour les autres agents, sans suppression', function (Role $role) {
    $manager = deletingAgent();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id]);
    $agent = deletingAgent($role, $manager->organization_id);

    inSpace($agent)->getJson("/api/v1/cga/members/{$member->id}")->assertOk()->assertJsonPath('data.can.delete', false);
    deleteMember($agent, $member)->assertForbidden();

    expect(trashedMember($manager, $member)?->trashed())->toBeFalse();
})->with([
    'expert-comptable' => [Role::CgaAccountantExpert],
    'comptable' => [Role::CgaAccountant],
    'juriste' => [Role::CgaLegal],
    'fiscaliste' => [Role::CgaTaxAdvisor],
    'chargé des cotisations' => [Role::CgaBillingOfficer],
    'formateur' => [Role::CgaTrainer],
    'secrétaire' => [Role::CgaSecretary],
]);

it('RG-ROLE-07 · le droit s\'ajuste par utilisateur : accordé à un comptable, retiré à un gérant', function () {
    $manager = deletingAgent();
    $first = Member::factory()->active()->create(['organization_id' => $manager->organization_id]);
    $second = Member::factory()->active()->create(['organization_id' => $manager->organization_id]);
    $accountant = withMembersDelete(deletingAgent(Role::CgaAccountant, $manager->organization_id), true);
    $restricted = withMembersDelete(deletingAgent(Role::CgaManager, $manager->organization_id), false);

    deleteMember($restricted, $first)->assertForbidden();
    deleteMember($accountant, $first)->assertNoContent();
    inSpace($restricted)->getJson("/api/v1/cga/members/{$second->id}")->assertOk()->assertJsonPath('data.can.delete', false);
});

it('RG-PTF-02 · un dossier du Cabinet n\'est supprimé que par qui voit ce portefeuille', function () {
    $manager = deletingAgent();
    $cabinet = Member::factory()->active()->cabinet()->create(['organization_id' => $manager->organization_id]);
    // Le formateur ne voit pas le Cabinet : même avec members.delete, le dossier lui est refusé.
    $trainer = withMembersDelete(deletingAgent(Role::CgaTrainer, $manager->organization_id), true);

    deleteMember($trainer, $cabinet)->assertForbidden();
    expect(trashedMember($manager, $cabinet)?->trashed())->toBeFalse();
});

it('RG-SEC-02 · le dossier d\'un autre CGA répond 404 ; un dossier déjà supprimé aussi', function () {
    $manager = deletingAgent();
    $elsewhere = Member::factory()->active()->create();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id]);

    deleteMember($manager, $elsewhere)->assertNotFound();
    deleteMember($manager, $member)->assertNoContent();
    deleteMember($manager, $member)->assertNotFound();

    expect(Member::query()->withoutGlobalScopes()->find($elsewhere->id)?->trashed())->toBeFalse();
});

it('refuse les espaces CNCGA et adhérent, et une personne sans session', function () {
    $manager = deletingAgent();
    $member = Member::factory()->active()->create(['organization_id' => $manager->organization_id]);

    expect(deleteMember(deletingAgent(Role::CncgaPresident), $member)->getStatusCode())->toBeIn([403, 404])
        ->and(deleteMember(deletingAgent(Role::MemberOwner, $manager->organization_id), $member)->getStatusCode())->toBeIn([403, 404]);
    $this->flushSession();
    auth()->forgetGuards();
    $this->deleteJson("/api/v1/cga/members/{$member->id}", ['reason' => 'x'])->assertUnauthorized();

    expect(trashedMember($manager, $member)?->trashed())->toBeFalse();
});
