<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Banking\Enums\BankAgreementStatus;
use App\Domain\Banking\Enums\ConsentMethod;
use App\Domain\Banking\Http\Middleware\EnsureBankingEnabled;
use App\Domain\Banking\Models\Bank;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Platform\Models\Setting;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Support\Config\SettingsService;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\BankingPieceTypeSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\Spa;

/*
 * Bancabilité, socle (06-IMPLEMENTATION-PLAN étape 10.1, PRD M18, 05-BACKEND-SCHEMA §15, décision 0022) :
 * tables du module, activation par CGA réservée au CNCGA et à l'administrateur (RG-BNK-00), module invisible
 * (404) dans un CGA où il est désactivé, 13 pièces par défaut (F-BNK-02), paramétrage du réseau contrôlé à
 * l'enregistrement (RG-BNK-03 à 05).
 */

function bankingNetwork(Role $role = Role::CncgaPresident): Membership
{
    return Membership::factory()->role($role)->create();
}

function bankingRefused(Closure $statement): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class);
}

/**
 * Paramétrage par défaut des critères (config/cga.php).
 *
 * @return array<string, mixed>
 */
function defaultBankingCriteria(): array
{
    return (array) config('cga.settings.banking.criteria.default');
}

describe('tables du module (05-BACKEND-SCHEMA §15)', function () {
    it('crée les tables de la bancabilité, identifiées par un ULID', function (string $table) {
        expect(Schema::hasTable($table))->toBeTrue()
            ->and(DB::selectOne('select data_type, character_maximum_length as length from information_schema.columns where table_name = ? and column_name = ?', [$table, 'id']))
            ->data_type->toBe('character')->length->toBe(26);
    })->with(['banking_consents', 'banking_piece_types', 'banking_pieces', 'banking_scores', 'banks', 'financing_requests']);

    it('RG-BNK-01 · un seul consentement en cours par dossier ; un accord écrit exige la pièce signée', function () {
        $consent = BankingConsent::factory()->create();
        $member = Tenancy::bypass(fn () => Member::query()->findOrFail($consent->member_id), 'Test : dossier du consentement.');

        bankingRefused(fn () => BankingConsent::factory()->create(['member_id' => $member->id]));
        bankingRefused(fn () => BankingConsent::factory()->create(['method' => ConsentMethod::Written, 'proof_file_id' => null]));
        bankingRefused(fn () => DB::table('banking_consents')->where('id', $consent->id)->update(['withdrawn_at' => now()]));

        // Après un retrait (avec son auteur), un nouveau consentement peut être enregistré.
        DB::table('banking_consents')->where('id', $consent->id)->update(['withdrawn_at' => now(), 'withdrawn_by_user_id' => $consent->recorded_by_user_id]);
        BankingConsent::factory()->create(['member_id' => $member->id]);

        expect(Tenancy::bypass(fn () => BankingConsent::query()->where('member_id', $member->id)->count(), 'Test : consentements du dossier.'))->toBe(2);
    });

    it('refuse une valeur hors liste, un score hors de 0 à 100 et un montant de demande nul', function () {
        $organization = Organization::factory()->create();

        bankingRefused(fn () => DB::table('banks')->insert(['id' => strtolower((string) Str::ulid()), 'name' => 'Banque', 'agreement_status' => 'inconnu', 'created_at' => now(), 'updated_at' => now()]));
        bankingRefused(fn () => DB::table('banking_piece_types')->insert(['id' => strtolower((string) Str::ulid()), 'code' => 'x', 'label' => 'X', 'category' => 'legal', 'automatic_source' => 'devin', 'created_at' => now(), 'updated_at' => now()]));
        bankingRefused(fn () => DB::table('banking_piece_types')->insert(['id' => strtolower((string) Str::ulid()), 'code' => 'y', 'label' => 'Y', 'category' => 'legal', 'validity_months' => 3, 'vintage_offset' => 1, 'created_at' => now(), 'updated_at' => now()]));
        $member = Member::factory()->active()->create(['organization_id' => $organization->id]);
        bankingRefused(fn () => DB::table('banking_scores')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => $organization->id, 'member_id' => $member->id, 'score' => 101, 'grade' => 'A', 'details' => '{}', 'compliance_level' => 'compliant', 'computed_at' => now()]));
        bankingRefused(fn () => DB::table('banking_scores')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => $organization->id, 'member_id' => $member->id, 'score' => 50, 'grade' => 'D', 'details' => '{}', 'compliance_level' => 'compliant', 'computed_at' => now()]));
        $type = BankingPieceType::factory()->create();
        bankingRefused(fn () => DB::table('banking_pieces')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => $organization->id, 'member_id' => $member->id, 'piece_type_id' => $type->id, 'source' => 'upload', 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]));
        $bank = Bank::factory()->create();
        $user = Membership::factory()->role(Role::CgaManager)->create(['organization_id' => $organization->id])->user;
        bankingRefused(fn () => DB::table('financing_requests')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => $organization->id, 'member_id' => $member->id, 'bank_id' => $bank->id, 'purpose' => 'Fonds de roulement', 'amount' => 0, 'requested_on' => now()->toDateString(), 'status' => 'preparing', 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]));
    });

    it('distingue les banques du réseau des partenaires locaux d\'un CGA', function () {
        $organization = Organization::factory()->create();
        $network = Bank::factory()->create();
        $local = Bank::factory()->create(['organization_id' => $organization->id, 'agreement_status' => BankAgreementStatus::Negotiating]);
        $other = Bank::factory()->create(['organization_id' => Organization::factory()->create()->id]);

        expect(Bank::query()->visibleTo($organization->id)->pluck('id')->sort()->values()->all())->toBe(collect([$network->id, $local->id])->sort()->values()->all())
            ->and(Bank::query()->visibleTo(null)->pluck('id')->all())->toBe([$network->id])
            ->and($network->isNetwork())->toBeTrue()
            ->and($local->isNetwork())->toBeFalse()
            ->and($other->agreement_status->label())->toBe('Convention signée');
    });
});

describe('pièces du dossier bancaire par défaut (F-BNK-02, RG-BNK-02)', function () {
    it('RG-BNK-02 · charge les 13 pièces, obligatoires ; régularité fiscale et CNPS valables 3 mois ; états financiers par millésime', function () {
        $this->seed(BankingPieceTypeSeeder::class);

        $types = BankingPieceType::query()->orderBy('sort_order')->get()->keyBy('code');
        expect($types)->toHaveCount(13)
            ->and($types->every(fn (BankingPieceType $type): bool => $type->mandatory && $type->active))->toBeTrue()
            ->and($types['tax_regularity']->validity_months)->toBe(3)
            ->and($types['cnps_certificate']->validity_months)->toBe(3)
            ->and($types['financial_statements_n1']->vintage_offset)->toBe(1)
            ->and($types['financial_statements_n2']->vintage_offset)->toBe(2)
            ->and($types['membership_certificate']->automatic_source)->toBe('membership_certificate')
            ->and($types['compliance_sheet']->automatic_source)->toBe('compliance')
            ->and($types->keys()->first())->toBe('rccm_statutes')
            ->and($types->keys()->last())->toBe('bank_statements_6m');
    });

    it('RG-BNK-03 · rejoué, ne recrée rien et ne remplace pas une pièce modifiée par le CNCGA', function () {
        $this->seed(BankingPieceTypeSeeder::class);
        $type = BankingPieceType::query()->where('code', 'cnps_certificate')->sole();
        $type->validity_months = 6;
        $type->mandatory = false;
        $type->save();

        $this->seed(BankingPieceTypeSeeder::class);

        expect(BankingPieceType::query()->count())->toBe(13)
            ->and($type->fresh()?->validity_months)->toBe(6)
            ->and($type->fresh()?->mandatory)->toBeFalse();
    });
});

describe('activation par CGA (RG-BNK-00)', function () {
    it('RG-BNK-00 · module désactivé par défaut ; la Présidente l\'active depuis la fiche du CGA, avant / après tracé', function () {
        $organization = Organization::factory()->create();
        expect($organization->fresh()?->banking_enabled)->toBeFalse();
        $president = bankingNetwork();

        inSpace($president)->getJson('/api/v1/network/organizations/'.$organization->id)
            ->assertOk()->assertJsonPath('data.banking_enabled', false)->assertJsonPath('data.can.manage_banking', true);

        inSpace($president)->putJson("/api/v1/network/organizations/{$organization->id}/banking", ['enabled' => true])
            ->assertOk()->assertJsonPath('data.id', $organization->id)->assertJsonPath('data.banking_enabled', true);

        expect($organization->fresh()?->banking_enabled)->toBeTrue();
        $audit = AuditLog::query()->where('subject_type', $organization->getMorphClass())->where('subject_id', $organization->id)->where('event', 'updated')->latest('id')->first();
        expect($audit?->user_id)->toBe($president->user_id)
            ->and($audit?->changes['banking_enabled'] ?? null)->toBe([false, true]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'organizations.banking.update', 'user_id' => $president->user_id]);

        // Désactiver masque le module sans rien effacer.
        inSpace($president)->putJson("/api/v1/network/organizations/{$organization->id}/banking", ['enabled' => false])
            ->assertOk()->assertJsonPath('data.banking_enabled', false);
    });

    it('RG-BNK-00 · le gestionnaire du CNCGA et l\'administrateur de la plateforme l\'activent aussi', function () {
        $organization = Organization::factory()->create();

        inSpace(bankingNetwork(Role::CncgaManager))->putJson("/api/v1/network/organizations/{$organization->id}/banking", ['enabled' => true])->assertOk();
        inSpace(Membership::factory()->role(Role::PlatformAdmin)->create())->putJson("/api/v1/platform/organizations/{$organization->id}/banking", ['enabled' => false])
            ->assertOk()->assertJsonPath('data.banking_enabled', false);
    });

    it('RG-BNK-00 · refusé (403) aux autres rôles du CNCGA, aux agents et aux adhérents d\'un CGA', function (Role $role) {
        $organization = Organization::factory()->create();
        $membership = $role->isMemberRole() || str_starts_with($role->value, 'cga_')
            ? Membership::factory()->role($role)->create(['organization_id' => $organization->id])
            : Membership::factory()->role($role)->create();

        inSpace($membership)->putJson("/api/v1/network/organizations/{$organization->id}/banking", ['enabled' => true])->assertForbidden();
        inSpace($membership)->putJson("/api/v1/platform/organizations/{$organization->id}/banking", ['enabled' => true])->assertForbidden();
        expect($organization->fresh()?->banking_enabled)->toBeFalse();
    })->with([Role::CncgaViewer, Role::CncgaDues, Role::CncgaTraining, Role::CgaManager, Role::CgaAccountantExpert, Role::MemberOwner]);

    it('RG-BNK-00 · ne vise qu\'un CGA (403 pour le CNCGA ou la plateforme), 404 pour un identifiant inconnu, 422 sans booléen', function () {
        $president = bankingNetwork();
        $cncga = Organization::query()->findOrFail($president->organization_id);
        $organization = Organization::factory()->create();
        $this->withHeaders(Spa::headers())->putJson("/api/v1/network/organizations/{$organization->id}/banking", ['enabled' => true])->assertUnauthorized();

        inSpace($president)->putJson("/api/v1/network/organizations/{$cncga->id}/banking", ['enabled' => true])->assertForbidden();
        inSpace($president)->putJson('/api/v1/network/organizations/'.strtolower((string) Str::ulid()).'/banking', ['enabled' => true])->assertNotFound();
        inSpace($president)->putJson("/api/v1/network/organizations/{$organization->id}/banking", [])->assertUnprocessable()->assertJsonValidationErrors('enabled');
        inSpace($president)->putJson("/api/v1/network/organizations/{$organization->id}/banking", ['enabled' => 'peut-être'])->assertUnprocessable()->assertJsonValidationErrors('enabled');
    });

    it('RG-BNK-00 · l\'espace du CGA dit si le module est activé (/me), sans moyen de l\'activer lui-même', function () {
        $organization = Organization::factory()->create(['banking_enabled' => true]);
        $manager = Membership::factory()->role(Role::CgaManager)->create(['organization_id' => $organization->id]);

        inSpace($manager)->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('data.memberships.0.organization.banking_enabled', true);
        inSpace($manager)->getJson('/api/v1/network/organizations/'.$organization->id)->assertForbidden();
    });

    it('RG-BNK-00 · module invisible (404) dans un CGA où il est désactivé, visible une fois activé ; jamais filtré hors CGA', function () {
        Route::middleware(['api', 'auth', 'tenant', 'banking'])->get('/api/v1/test-banking', fn () => response()->json(['ok' => true]));
        $organization = Organization::factory()->create();
        $manager = Membership::factory()->role(Role::CgaManager)->create(['organization_id' => $organization->id]);
        $member = Membership::factory()->role(Role::MemberOwner)->create(['organization_id' => $organization->id]);

        inSpace($manager)->getJson('/api/v1/test-banking')->assertNotFound();
        inSpace($member)->getJson('/api/v1/test-banking')->assertNotFound();

        $organization->banking_enabled = true;
        $organization->save();

        inSpace($manager)->getJson('/api/v1/test-banking')->assertOk();
        inSpace($member)->getJson('/api/v1/test-banking')->assertOk();
        inSpace(bankingNetwork())->getJson('/api/v1/test-banking')->assertOk();
        expect(app()->make(EnsureBankingEnabled::class))->toBeInstanceOf(EnsureBankingEnabled::class);
    });
});

describe('paramétrage du réseau (F-BNK-08, RG-BNK-03 à 05)', function () {
    it('RG-BNK-03 · paramètres par défaut : 60 / 15 / 15 / 10, notes A ≥ 85 et B ≥ 65, grille 100 / 50 / 0, texte du consentement', function () {
        $settings = app(SettingsService::class);
        $criteria = $settings->get('banking.criteria');

        expect(collect($criteria)->map(fn (array $criterion): int => $criterion['weight'])->all())
            ->toBe(['solvency' => 60, 'compliance' => 15, 'diligence' => 15, 'bank_opinion' => 10])
            ->and($criteria['solvency']['sub'])->toBe(['revenue_band' => 50, 'tax_recovery' => 50])
            ->and($criteria['compliance']['sub'])->toBe(['pieces' => 50, 'declared_level' => 50])
            ->and($criteria['bank_opinion']['scale'])->toBe(['favorable' => 100, 'reserved' => 50, 'unfavorable' => 0, 'none' => 50])
            ->and($settings->get('banking.grades'))->toBe(['A' => 85, 'B' => 65])
            ->and($settings->get('banking.compliance_scale'))->toBe(['compliant' => 100, 'partial' => 50, 'non_compliant' => 0])
            ->and($settings->get('banking.seniority'))->toBe(['full_score_years' => 3, 'intermediate_score' => 50])
            ->and($settings->get('banking.consent_text'))->toContain('retirer mon accord');

        $listed = inSpace(bankingNetwork())->getJson('/api/v1/network/settings?group=banking')->assertOk();
        expect(collect($listed->json('data'))->pluck('key')->all())
            ->toBe(['banking.compliance_scale', 'banking.consent_text', 'banking.criteria', 'banking.grades', 'banking.seniority'])
            ->and(collect($listed->json('data'))->firstWhere('key', 'banking.criteria'))
            ->toMatchArray(['group_label' => 'Bancabilité', 'label' => 'Critères, sous-critères et poids du score', 'can' => ['update' => true]]);
    });

    it('RG-BNK-03 · des poids dont la somme ne fait pas 100 sont refusés (critères et sous-critères)', function () {
        $president = bankingNetwork();
        $criteria = defaultBankingCriteria();

        $unbalanced = $criteria;
        $unbalanced['solvency']['weight'] = 50;
        inSpace($president)->putJson('/api/v1/network/settings/banking.criteria', ['value' => $unbalanced])
            ->assertUnprocessable()->assertJsonValidationErrors('value')
            ->assertJsonPath('errors.value.0', 'La somme des poids de banking.criteria doit faire 100.');

        $subUnbalanced = $criteria;
        $subUnbalanced['diligence']['sub']['fees_up_to_date'] = 40;
        inSpace($president)->putJson('/api/v1/network/settings/banking.criteria', ['value' => $subUnbalanced])
            ->assertUnprocessable()->assertJsonValidationErrors('value.diligence.sub');

        $unknown = $criteria;
        $unknown['seniority'] = ['weight' => 0];
        inSpace($president)->putJson('/api/v1/network/settings/banking.criteria', ['value' => $unknown])->assertUnprocessable();

        $badBands = $criteria;
        $badBands['solvency']['revenue_bands'] = [['min' => 0, 'score' => 120], ['min' => 0, 'score' => 50]];
        inSpace($president)->putJson('/api/v1/network/settings/banking.criteria', ['value' => $badBands])
            ->assertUnprocessable()->assertJsonValidationErrors(['value.solvency.revenue_bands.0.score', 'value.solvency.revenue_bands.0.min']);

        expect(app(SettingsService::class)->get('banking.criteria'))->toEqual($criteria);
    });

    it('RG-BNK-03 · RG-BNK-05 · nouveau paramétrage enregistré et tracé ; « Revenir aux valeurs par défaut »', function () {
        $president = bankingNetwork(Role::CncgaManager);
        $criteria = defaultBankingCriteria();
        $criteria['solvency']['weight'] = 50;
        $criteria['bank_opinion']['weight'] = 20;
        $criteria['solvency']['revenue_bands'][] = ['min' => 500_000_000, 'score' => 100];

        inSpace($president)->putJson('/api/v1/network/settings/banking.criteria', ['value' => $criteria])->assertOk()->assertJsonPath('data.is_default', false);
        inSpace($president)->putJson('/api/v1/network/settings/banking.grades', ['value' => ['A' => 80, 'B' => 60]])->assertOk();

        expect(app(SettingsService::class)->get('banking.criteria'))->toEqual($criteria)
            ->and(app(SettingsService::class)->get('banking.grades'))->toBe(['A' => 80, 'B' => 60]);
        $audit = AuditLog::query()->where('subject_type', (new Setting)->getMorphClass())->latest('id')->first();
        expect($audit?->user_id)->toBe($president->user_id);

        inSpace($president)->deleteJson('/api/v1/network/settings/banking.criteria')->assertOk()->assertJsonPath('data.is_default', true);
        expect(app(SettingsService::class)->get('banking.criteria'))->toEqual(defaultBankingCriteria());
    });

    it('RG-BNK-03 · seuil B sous le seuil A ; grille, ancienneté et texte contrôlés', function () {
        $president = bankingNetwork();

        inSpace($president)->putJson('/api/v1/network/settings/banking.grades', ['value' => ['A' => 70, 'B' => 70]])
            ->assertUnprocessable()->assertJsonValidationErrors('value.B');
        inSpace($president)->putJson('/api/v1/network/settings/banking.compliance_scale', ['value' => ['compliant' => 100, 'partial' => 150, 'non_compliant' => 0]])
            ->assertUnprocessable()->assertJsonValidationErrors('value.partial');
        inSpace($president)->putJson('/api/v1/network/settings/banking.seniority', ['value' => ['full_score_years' => 0, 'intermediate_score' => 50]])
            ->assertUnprocessable()->assertJsonValidationErrors('value.full_score_years');
        inSpace($president)->putJson('/api/v1/network/settings/banking.consent_text', ['value' => 'Trop court'])
            ->assertUnprocessable()->assertJsonValidationErrors('value');
        inSpace($president)->putJson('/api/v1/network/settings/banking.seniority', ['value' => ['full_score_years' => 5, 'intermediate_score' => 40]])->assertOk();
    });

    it('RG-BNK-04 · commun à tout le réseau : un CGA ne le modifie pas, la consultation du réseau seule non plus', function () {
        $organization = Organization::factory()->create(['banking_enabled' => true]);

        inSpace(Membership::factory()->role(Role::CgaManager)->create(['organization_id' => $organization->id]))
            ->putJson('/api/v1/network/settings/banking.grades', ['value' => ['A' => 80, 'B' => 60]])->assertForbidden();
        inSpace(bankingNetwork(Role::CncgaViewer))
            ->putJson('/api/v1/network/settings/banking.grades', ['value' => ['A' => 80, 'B' => 60]])->assertForbidden();

        expect(app(SettingsService::class)->get('banking.grades'))->toBe(['A' => 85, 'B' => 65]);
    });

    it('contrôle « weights_total » : liste de nombres ou d\'objets pondérés, valeur vide ou non entière refusée', function () {
        $check = fn (mixed $value, string $total = '100'): bool => validator(['poids' => $value], ['poids' => "weights_total:{$total}"])->passes();

        expect($check([60, 40]))->toBeTrue()
            ->and($check(['a' => ['weight' => 30], 'b' => ['weight' => 70]]))->toBeTrue()
            ->and($check([10, 10], '20'))->toBeTrue()
            ->and($check([60, 30]))->toBeFalse()
            ->and($check([]))->toBeFalse()
            ->and($check('100'))->toBeFalse()
            ->and($check([50, '50']))->toBeFalse()
            ->and($check([['poids' => 100]]))->toBeFalse();
    });
});
