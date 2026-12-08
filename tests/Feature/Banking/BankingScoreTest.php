<?php

use App\Domain\Banking\Actions\ComputeBankingScore;
use App\Domain\Banking\Enums\BankOpinion;
use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Enums\Grade;
use App\Domain\Banking\Jobs\RecalculateBankingScores;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingPiece;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Banking\Support\BankingScoreCalculator;
use App\Domain\Closing\Models\ClosingCampaign;
use App\Domain\Closing\Models\ClosingCampaignItem;
use App\Domain\Members\Enums\RevenueKind;
use App\Domain\Members\Enums\RevenueSource;
use App\Domain\Members\Models\Member;
use App\Domain\Members\Models\MemberRevenue;
use App\Domain\Obligations\Enums\InstanceKind;
use App\Domain\Obligations\Enums\InstanceStatus;
use App\Domain\Obligations\Enums\ObligationCategory;
use App\Domain\Obligations\Models\MemberObligation;
use App\Domain\Obligations\Models\ObligationInstance;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Payments\Enums\ChargeStatus;
use App\Domain\Payments\Models\MemberCharge;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Support\Config\SettingsService;
use App\Support\Http\Exceptions\BusinessRuleException;
use App\Support\Logging\ActivityLogger;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * Score de bancabilité (06-IMPLEMENTATION-PLAN étape 10.2, F-BNK-03, RG-BNK-03 à 05, décision 0022) : 4 critères et
 * leurs sous-critères calculés depuis le dossier et le paramétrage du réseau, sous-critère sans objet écarté, note
 * selon les seuils, historisation avec le paramétrage utilisé, recalcul global sans toucher aux scores passés.
 */

function bsRevenue(Member $member, int $year, int $amount, RevenueKind $kind): void
{
    Tenancy::bypass(static function () use ($member, $year, $amount, $kind): void {
        $revenue = new MemberRevenue;
        $revenue->organization_id = $member->organization_id;
        $revenue->member_id = $member->id;
        $revenue->year = $year;
        $revenue->amount = $amount;
        $revenue->kind = $kind;
        $revenue->source = RevenueSource::Entry;
        $revenue->save();
    }, 'Test : chiffre d\'affaires.');
}

/**
 * @param  array<string, mixed>  $attributes
 */
function bsInstance(Member $member, string $period, array $attributes): ObligationInstance
{
    static $obligations = [];
    $obligations[$member->id] ??= MemberObligation::factory()->create(['member_id' => $member->id]);

    return ObligationInstance::factory()->create(['member_obligation_id' => $obligations[$member->id]->id, 'period_label' => $period, ...$attributes]);
}

function bsScoreUrl(Member $member): string
{
    return "/api/v1/cga/members/{$member->id}/banking/score";
}

beforeEach(function () {
    $this->travelTo('2026-11-28 10:00:00');
    $this->cga = Organization::factory()->profileComplete()->create(['banking_enabled' => true]);
    $this->manager = Membership::factory()->role(Role::CgaManager)->create(['organization_id' => $this->cga->id]);
    $this->member = Member::factory()->active()->create(['organization_id' => $this->cga->id]);
    BankingConsent::factory()->create(['member_id' => $this->member->id]);
    // Paramétrage de pièces réduit : deux pièces déposées et la fiche de conformité, toutes obligatoires.
    $this->typeA = BankingPieceType::factory()->create(['code' => 'piece_a', 'sort_order' => 10]);
    $this->typeB = BankingPieceType::factory()->create(['code' => 'piece_b', 'sort_order' => 20]);
    BankingPieceType::factory()->create(['code' => 'conformite', 'automatic_source' => 'compliance', 'sort_order' => 30]);
});

describe('calcul (F-BNK-03)', function () {
    it('RG-BNK-03 · 4 critères pondérés 60 / 15 / 15 / 10 et leurs sous-critères, depuis le dossier', function () {
        bsRevenue($this->member, 2025, 60_000_000, RevenueKind::Actual);
        bsRevenue($this->member, 2025, 10_000_000, RevenueKind::Forecast);
        // Impôts dus sur 12 mois : 1 000 000, dont 750 000 payés ; une échéance à venir et une annulée ne comptent pas.
        bsInstance($this->member, '2026-03', ['kind' => InstanceKind::Payment, 'due_date' => '2026-03-15', 'amount_due' => 600_000, 'amount_paid' => 600_000, 'status' => InstanceStatus::Paid]);
        bsInstance($this->member, '2026-09', ['kind' => InstanceKind::Payment, 'due_date' => '2026-09-15', 'amount_due' => 400_000, 'amount_paid' => 150_000, 'status' => InstanceStatus::PartiallyPaid]);
        bsInstance($this->member, '2026-12', ['kind' => InstanceKind::Payment, 'due_date' => '2026-12-15', 'amount_due' => 1_000_000]);
        bsInstance($this->member, '2026-05', ['kind' => InstanceKind::Payment, 'due_date' => '2026-05-15', 'amount_due' => 900_000, 'status' => InstanceStatus::Cancelled]);
        bsInstance($this->member, '2025-06', ['kind' => InstanceKind::Payment, 'due_date' => '2025-06-15', 'amount_due' => 900_000]);
        // Déclarations : une dans les délais, une en retard.
        bsInstance($this->member, '2026-04', ['kind' => InstanceKind::Declaration, 'due_date' => '2026-04-15', 'done_at' => '2026-04-10', 'status' => InstanceStatus::Done]);
        bsInstance($this->member, '2026-07', ['kind' => InstanceKind::Declaration, 'category' => ObligationCategory::Cnps, 'due_date' => '2026-07-15', 'done_at' => '2026-07-20', 'status' => InstanceStatus::Done]);
        BankingPiece::factory()->create(['member_id' => $this->member->id, 'piece_type_id' => $this->typeA->id]);

        $response = inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'partial', 'bank_opinion' => 'favorable'])
            ->assertCreated()
            ->assertJsonPath('data.score', 74)
            ->assertJsonPath('data.grade', 'B')
            ->assertJsonPath('data.compliance_level', 'partial')
            ->assertJsonPath('data.bank_opinion_label', 'Favorable');
        $criteria = collect($response->json('data.criteria'))->keyBy('key');
        $sub = fn (string $criterion): array => collect($criteria[$criterion]['sub'])->keyBy('key')->all();

        expect($criteria['solvency'])->toMatchArray(['label' => 'Solvabilité / poids économique', 'weight' => 60, 'score' => 75, 'points' => 45])
            ->and($sub('solvency')['revenue_band'])->toMatchArray(['score' => 75, 'value' => ['year' => 2025, 'amount' => 60_000_000, 'kind' => 'actual']])
            ->and($sub('solvency')['tax_recovery'])->toMatchArray(['score' => 75, 'value' => ['due' => 1_000_000, 'paid' => 750_000, 'rate' => 75]])
            ->and($sub('compliance')['pieces']['value'])->toBe(['available' => 2, 'required' => 3, 'rate' => 66.67])
            ->and($sub('compliance')['declared_level'])->toMatchArray(['score' => 50, 'value' => 'partial'])
            ->and($criteria['compliance']['points'])->toEqual(8.75)
            ->and($sub('diligence')['on_time_filings']['value'])->toBe(['due' => 2, 'on_time' => 1, 'rate' => 50])
            ->and($sub('diligence')['fees_up_to_date'])->toMatchArray(['score' => 100, 'value' => ['overdue' => 0, 'rate' => 100]])
            ->and($sub('diligence')['closing_pieces_on_time'])->toMatchArray(['applicable' => false, 'score' => null, 'value' => null])
            ->and($criteria['diligence']['score'])->toEqual(66.67)
            ->and($criteria['bank_opinion'])->toMatchArray(['label' => 'Avis bancaire', 'weight' => 10, 'score' => 100, 'points' => 10, 'value' => 'favorable'])
            ->and($response->json('data.period'))->toBe(['from' => '2025-11-28', 'to' => '2026-11-28'])
            ->and($response->json('data.settings_version'))->toBe(app(SettingsService::class)->version());
        $this->assertDatabaseHas('activity_logs', ['action' => 'banking.score.compute', 'user_id' => $this->manager->user_id]);
    });

    it('F-BNK-03 · sous-critère sans objet écarté et son poids reporté ; sans avis : 50 ; honoraires impayés : 0', function () {
        bsRevenue($this->member, 2026, 5_000_000, RevenueKind::Forecast);
        MemberCharge::factory()->fees()->create(['member_id' => $this->member->id, 'status' => ChargeStatus::Overdue, 'due_date' => '2026-09-01']);

        inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'non_compliant', 'bank_opinion' => null])
            ->assertCreated()
            // Solvabilité 25 (tranche seule) × 60 % = 15 ; conformité (33,33 + 0) / 2 × 15 % = 2,5 ; assiduité 0 ; avis 50 × 10 % = 5.
            ->assertJsonPath('data.score', 23)
            ->assertJsonPath('data.grade', 'C')
            ->assertJsonPath('data.bank_opinion', null)
            ->assertJsonPath('data.bank_opinion_label', 'Sans avis')
            ->assertJsonPath('data.criteria.0.sub.1.applicable', false)
            ->assertJsonPath('data.criteria.3.value', 'none');
    });

    it('F-BNK-03 · sans chiffre d\'affaires connu, la tranche vaut 0 ; barème par tranches', function () {
        $calculator = app(BankingScoreCalculator::class);
        $bands = (array) config('cga.settings.banking.criteria.default.solvency.revenue_bands');

        expect($calculator->revenueBand(null, $bands))->toEqual(0.0)
            ->and($calculator->revenueBand(9_999_999, $bands))->toEqual(25.0)
            ->and($calculator->revenueBand(10_000_000, $bands))->toEqual(50.0)
            ->and($calculator->revenueBand(149_999_999, $bands))->toEqual(75.0)
            ->and($calculator->revenueBand(150_000_000, $bands))->toEqual(100.0)
            ->and($calculator->revenueBand(5, [['min' => 10, 'score' => 40]]))->toEqual(0.0);
    });

    it('F-OBL-08 · pièces de clôture remises à temps : dernière campagne dont l\'étape « pièces » est échue', function () {
        $campaign = ClosingCampaign::factory()->create(['organization_id' => $this->cga->id, 'fiscal_year' => 2025, 'steps' => [['code' => 'pieces', 'due' => '2026-01-30'], ['code' => 'filing', 'due' => '2026-05-30']]]);
        ClosingCampaignItem::factory()->create(['campaign_id' => $campaign->id, 'member_id' => $this->member->id, 'step_pieces_at' => '2026-02-05']);
        $next = ClosingCampaign::factory()->create(['organization_id' => $this->cga->id, 'fiscal_year' => 2026]);
        ClosingCampaignItem::factory()->create(['campaign_id' => $next->id, 'member_id' => $this->member->id]);

        $sub = collect(inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'compliant', 'bank_opinion' => null])
            ->assertCreated()->json('data.criteria.2.sub'))->keyBy('key');

        expect($sub['closing_pieces_on_time'])->toMatchArray(['applicable' => true, 'score' => 0, 'value' => ['fiscal_year' => 2025, 'due' => '2026-01-30', 'given' => '2026-02-05', 'rate' => 0]]);
    });

    it('RG-BNK-03 · la note suit les seuils A et B du paramétrage', function () {
        bsRevenue($this->member, 2025, 200_000_000, RevenueKind::Actual);
        BankingPiece::factory()->create(['member_id' => $this->member->id, 'piece_type_id' => $this->typeA->id]);
        BankingPiece::factory()->create(['member_id' => $this->member->id, 'piece_type_id' => $this->typeB->id]);

        // 60 + 15 + 15 (honoraires à jour) + 10 = 100.
        inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'compliant', 'bank_opinion' => 'favorable'])
            ->assertCreated()->assertJsonPath('data.score', 100)->assertJsonPath('data.grade', 'A');

        app(SettingsService::class)->set('banking.grades', ['A' => 101 - 1, 'B' => 99]);
        inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'partial', 'bank_opinion' => 'favorable'])
            ->assertCreated()->assertJsonPath('data.grade', 'C');
    });

    it('422 sans niveau de conformité ou pour une valeur hors liste ; 403 hors banking.manage', function () {
        inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['bank_opinion' => null])->assertUnprocessable()->assertJsonValidationErrors('compliance_level');
        inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'excellent', 'bank_opinion' => 'enthousiaste'])
            ->assertUnprocessable()->assertJsonValidationErrors(['compliance_level', 'bank_opinion']);
        inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'compliant'])->assertUnprocessable()->assertJsonValidationErrors('bank_opinion');
        inSpace(Membership::factory()->role(Role::CgaSecretary)->create(['organization_id' => $this->cga->id]))
            ->postJson(bsScoreUrl($this->member), ['compliance_level' => 'compliant', 'bank_opinion' => null])->assertForbidden();
    });
});

describe('historisation et recalcul (RG-BNK-04, RG-BNK-05)', function () {
    it('RG-BNK-04 · chaque score garde le paramétrage utilisé ; une modification ne recalcule pas les scores passés', function () {
        inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'compliant', 'bank_opinion' => 'reserved'])->assertCreated();
        $first = Tenancy::bypass(fn () => BankingScore::query()->sole(), 'Test.');
        $version = app(SettingsService::class)->version();

        $criteria = (array) config('cga.settings.banking.criteria.default');
        $criteria['bank_opinion']['weight'] = 40;
        $criteria['solvency']['weight'] = 30;
        app(SettingsService::class)->set('banking.criteria', $criteria);

        $first = Tenancy::bypass(fn () => $first->fresh(), 'Test.');
        expect($first?->details['settings']['criteria']['solvency']['weight'])->toBe(60)
            ->and($first->details['settings']['settings_version'])->toBe($version)
            ->and($first->details['settings']['grades'])->toBe(['A' => 85, 'B' => 65])
            ->and($first->computed_by)->toBe($this->manager->user_id);

        inSpace($this->manager)->postJson(bsScoreUrl($this->member), ['compliance_level' => 'compliant', 'bank_opinion' => 'reserved'])->assertCreated()
            ->assertJsonPath('data.criteria.0.weight', 30)
            ->assertJsonPath('data.criteria.3.weight', 40);
        expect(Tenancy::bypass(fn () => BankingScore::query()->count(), 'Test.'))->toBe(2);

        inSpace($this->manager)->getJson("/api/v1/cga/members/{$this->member->id}/banking")->assertOk()
            ->assertJsonCount(2, 'data.scores')
            ->assertJsonPath('data.score.criteria.0.weight', 30);
    });

    it('RG-BNK-04 · « Recalculer tous les scores » : file de fond, réservé au CNCGA, sans donnée nominative', function () {
        Queue::fake();
        BankingScore::factory()->create(['member_id' => $this->member->id]);
        $president = Membership::factory()->role(Role::CncgaPresident)->create();

        inSpace($president)->postJson('/api/v1/network/banking/scores/recalculate')->assertAccepted()->assertExactJson(['data' => ['queued' => 1]]);
        Queue::assertPushed(RecalculateBankingScores::class, fn (RecalculateBankingScores $job): bool => $job->launchedBy === $president->user_id);

        inSpace(Membership::factory()->role(Role::CncgaViewer)->create())->postJson('/api/v1/network/banking/scores/recalculate')->assertForbidden();
        inSpace($this->manager)->postJson('/api/v1/network/banking/scores/recalculate')->assertForbidden();
    });

    it('décision 0026 · le nombre de dossiers à recalculer ignore un adhérent supprimé, comme le recalcul', function () {
        Queue::fake();
        BankingScore::factory()->create(['member_id' => $this->member->id]);
        $gone = Member::factory()->active()->create(['organization_id' => $this->cga->id]);
        BankingConsent::factory()->create(['member_id' => $gone->id]);
        BankingScore::factory()->create(['member_id' => $gone->id]);
        trashMember($gone->id);

        inSpace(Membership::factory()->role(Role::CncgaPresident)->create())->postJson('/api/v1/network/banking/scores/recalculate')
            ->assertAccepted()->assertExactJson(['data' => ['queued' => 1]]);
    });

    it('RG-BNK-04 · le recalcul crée un nouveau score par dossier avec le dernier niveau et le dernier avis ; dossier gelé passé', function () {
        BankingScore::factory()->create(['member_id' => $this->member->id, 'compliance_level' => ComplianceLevel::Partial, 'bank_opinion' => BankOpinion::Unfavorable, 'computed_at' => '2026-10-01 09:00:00']);
        $frozen = Member::factory()->active()->create(['organization_id' => $this->cga->id]);
        BankingConsent::factory()->create(['member_id' => $frozen->id, 'withdrawn_at' => now(), 'withdrawn_by_user_id' => $this->manager->user_id]);
        BankingScore::factory()->create(['member_id' => $frozen->id]);
        $otherCentre = Member::factory()->active()->create();
        BankingConsent::factory()->create(['member_id' => $otherCentre->id]);
        BankingScore::factory()->create(['member_id' => $otherCentre->id]);
        $launcher = Membership::factory()->role(Role::CncgaPresident)->create();

        (new RecalculateBankingScores($launcher->user_id))->handle(app(ComputeBankingScore::class), app(ActivityLogger::class));

        $scores = Tenancy::bypass(fn () => BankingScore::query()->orderBy('computed_at')->get()->groupBy('member_id'), 'Test.');
        $latest = $scores[$this->member->id]->last();
        expect($scores[$this->member->id])->toHaveCount(2)
            ->and($latest->compliance_level)->toBe(ComplianceLevel::Partial)
            ->and($latest->bank_opinion)->toBe(BankOpinion::Unfavorable)
            ->and($latest->computed_by)->toBe($launcher->user_id)
            ->and($scores[$frozen->id])->toHaveCount(1)
            ->and($scores[$otherCentre->id])->toHaveCount(2)
            ->and($latest->grade)->toBeInstanceOf(Grade::class);
        $this->assertDatabaseHas('activity_logs', ['action' => 'banking.recalculation_finished', 'user_id' => $launcher->user_id]);
    });

    it('RG-BNK-04 · un dossier refusé pendant le recalcul (règle métier) est passé et noté au journal, les autres continuent', function () {
        BankingScore::factory()->create(['member_id' => $this->member->id]);
        $launcher = Membership::factory()->role(Role::CncgaPresident)->create();
        // Consentement retiré entre la sélection des dossiers et leur calcul.
        $refusing = new class(app(BankingDossier::class), app(BankingScoreCalculator::class)) extends ComputeBankingScore
        {
            public function execute(Member $member, ComplianceLevel $compliance, ?BankOpinion $opinion, ?string $actorId): BankingScore
            {
                throw new BusinessRuleException('banking_consent_required');
            }
        };

        (new RecalculateBankingScores($launcher->user_id))->handle($refusing, app(ActivityLogger::class));

        $this->assertDatabaseHas('activity_logs', ['action' => 'banking.recalculation_skipped', 'subject_id' => $this->member->id, 'error_code' => 'banking_consent_required', 'user_id' => $launcher->user_id]);
        $finished = DB::table('activity_logs')->where('action', 'banking.recalculation_finished')->sole();
        expect(json_decode((string) $finished->params, true))->toEqualCanonicalizing(['computed' => 0, 'skipped' => 1]);
    });
});
