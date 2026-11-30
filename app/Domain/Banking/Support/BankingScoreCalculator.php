<?php

namespace App\Domain\Banking\Support;

use App\Domain\Banking\Data\PieceState;
use App\Domain\Banking\Enums\BankOpinion;
use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Enums\Grade;
use App\Domain\Members\Models\Member;
use App\Support\Config\SettingsService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Score de bancabilité sur 100 (F-BNK-03, RG-BNK-03, 04, décision 0022), entièrement tiré du paramétrage du réseau :
 * - solvabilité / poids économique : tranche de chiffre d'affaires (barème) et recouvrement des impôts sur 12 mois ;
 * - conformité : pièces obligatoires disponibles et valides, niveau de conformité déclaré par le CGA (grille) ;
 * - assiduité / réactivité : déclarations dans les délais sur 12 mois, honoraires à jour, pièces de clôture à temps ;
 * - avis bancaire saisi par le CGA (barème, « sans avis » quand il n'y en a pas).
 *
 * Chaque critère vaut la moyenne de ses sous-critères pondérée par leurs poids ; un sous-critère sans objet est
 * écarté et son poids reporté sur les autres. Sans chiffre d'affaires connu, la tranche vaut 0. La note suit les
 * seuils A et B. Le détail garde les mesures, les points et le paramétrage utilisé, avec settings.version.
 */
class BankingScoreCalculator
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly BankingMeasures $measures,
        private readonly BankingDossier $dossier,
    ) {}

    /**
     * @return array{score: int, grade: Grade, details: array<string, mixed>}
     */
    public function compute(Member $member, ComplianceLevel $compliance, ?BankOpinion $opinion, ?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::parse($today ?? today())->startOfDay();
        $from = $today->subMonthsNoOverflow(12);
        /** @var array<string, array<string, mixed>> $criteria */
        $criteria = (array) $this->settings->get('banking.criteria');
        /** @var array{A: int, B: int} $grades */
        $grades = (array) $this->settings->get('banking.grades');
        /** @var array<string, int> $complianceScale */
        $complianceScale = (array) $this->settings->get('banking.compliance_scale');

        $revenue = $this->measures->revenue($member, $today);
        $tax = $this->measures->taxRecovery($member, $from, $today);
        $pieces = $this->piecesMeasure($this->dossier->pieces($member, $compliance, $today));
        $filings = $this->measures->onTimeFilings($member, $from, $today);
        $fees = $this->measures->feesUpToDate($member);
        $closing = $this->measures->closingPiecesOnTime($member, $today);
        $opinionKey = $opinion === null ? 'none' : $opinion->value;

        $details = [
            'solvency' => $this->criterion($criteria['solvency'], [
                'revenue_band' => ['value' => $revenue, 'score' => $this->revenueBand($revenue['amount'] ?? null, (array) ($criteria['solvency']['revenue_bands'] ?? []))],
                'tax_recovery' => ['value' => $tax, 'score' => $tax['rate'] ?? null],
            ]),
            'compliance' => $this->criterion($criteria['compliance'], [
                'pieces' => ['value' => $pieces, 'score' => $pieces['rate'] ?? null],
                'declared_level' => ['value' => $compliance->value, 'score' => (float) ($complianceScale[$compliance->value] ?? 0)],
            ]),
            'diligence' => $this->criterion($criteria['diligence'], [
                'on_time_filings' => ['value' => $filings, 'score' => $filings['rate'] ?? null],
                'fees_up_to_date' => ['value' => $fees, 'score' => $fees['rate']],
                'closing_pieces_on_time' => ['value' => $closing, 'score' => $closing['rate'] ?? null],
            ]),
            'bank_opinion' => $this->opinion($criteria['bank_opinion'], $opinionKey),
        ];

        $total = 0.0;
        foreach ($details as $criterion) {
            $total += $criterion['points'];
        }
        $score = max(0, min(100, (int) round($total)));
        $grade = $score >= (int) $grades['A'] ? Grade::A : ($score >= (int) $grades['B'] ? Grade::B : Grade::C);

        return [
            'score' => $score,
            'grade' => $grade,
            'details' => [
                'criteria' => $details,
                'period' => ['from' => $from->toDateString(), 'to' => $today->toDateString()],
                'settings' => [
                    'criteria' => $criteria,
                    'grades' => $grades,
                    'compliance_scale' => $complianceScale,
                    'settings_version' => $this->settings->version(),
                ],
            ],
        ];
    }

    /**
     * Note d'une tranche de chiffre d'affaires : celle de la plus haute tranche atteinte, 0 sans chiffre d'affaires.
     *
     * @param  array<int, mixed>  $bands
     */
    public function revenueBand(?int $amount, array $bands): float
    {
        if ($amount === null) {
            return 0.0;
        }
        $score = 0;
        $reached = -1;
        foreach ($bands as $band) {
            $min = (int) ($band['min'] ?? 0);
            if ($amount >= $min && $min > $reached) {
                $reached = $min;
                $score = (int) ($band['score'] ?? 0);
            }
        }

        return (float) $score;
    }

    /**
     * @param  array<string, mixed>  $settings  poids du critère et de ses sous-critères
     * @param  array<string, array{value: mixed, score: float|null}>  $subs
     * @return array{weight: int, score: float, points: float, sub: array<string, array<string, mixed>>}
     */
    private function criterion(array $settings, array $subs): array
    {
        $weight = (int) $settings['weight'];
        /** @var array<string, int> $subWeights */
        $subWeights = (array) $settings['sub'];
        $weighted = 0.0;
        $applicableWeight = 0;
        $detail = [];
        foreach ($subs as $key => $sub) {
            $subWeight = (int) ($subWeights[$key] ?? 0);
            $applicable = $sub['score'] !== null;
            if ($applicable) {
                $weighted += $subWeight * (float) $sub['score'];
                $applicableWeight += $subWeight;
            }
            $detail[$key] = ['weight' => $subWeight, 'applicable' => $applicable, 'value' => $sub['value'], 'score' => $applicable ? round((float) $sub['score'], 2) : null];
        }
        $score = $applicableWeight > 0 ? $weighted / $applicableWeight : 0.0;

        return ['weight' => $weight, 'score' => round($score, 2), 'points' => round($score * $weight / 100, 2), 'sub' => $detail];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{weight: int, score: float, points: float, value: string}
     */
    private function opinion(array $settings, string $key): array
    {
        $weight = (int) $settings['weight'];
        $score = (float) ((array) $settings['scale'])[$key];

        return ['weight' => $weight, 'score' => $score, 'points' => round($score * $weight / 100, 2), 'value' => $key];
    }

    /**
     * Pièces obligatoires disponibles et valides ; sans objet quand aucune pièce n'est obligatoire.
     *
     * @param  list<PieceState>  $pieces
     * @return array{available: int, required: int, rate: float}|null
     */
    private function piecesMeasure(array $pieces): ?array
    {
        $mandatory = array_values(array_filter($pieces, static fn (PieceState $state): bool => $state->type->mandatory));
        if ($mandatory === []) {
            return null;
        }
        $available = count(array_filter($mandatory, static fn (PieceState $state): bool => $state->available()));

        return ['available' => $available, 'required' => count($mandatory), 'rate' => round($available * 100 / count($mandatory), 2)];
    }
}
