<?php

namespace App\Domain\Banking\Support;

use App\Domain\Closing\Enums\ClosingStep;
use App\Domain\Closing\Models\ClosingCampaignItem;
use App\Domain\Members\Enums\RevenueKind;
use App\Domain\Members\Models\Member;
use App\Domain\Members\Models\MemberRevenue;
use App\Domain\Obligations\Enums\InstanceKind;
use App\Domain\Obligations\Enums\InstanceStatus;
use App\Domain\Obligations\Enums\ObligationCategory;
use App\Domain\Obligations\Models\ObligationInstance;
use App\Domain\Payments\Enums\ChargeKind;
use App\Domain\Payments\Enums\ChargeStatus;
use App\Domain\Payments\Models\MemberCharge;
use Carbon\CarbonImmutable;

/**
 * Mesures du score de bancabilité tirées du dossier (F-BNK-03, décision 0022), sur les 12 mois qui précèdent le
 * calcul. Une mesure sans objet (aucune échéance dans la période…) vaut null : le sous-critère est alors écarté et
 * son poids reporté sur les autres sous-critères du critère.
 */
class BankingMeasures
{
    /**
     * Chiffre d'affaires le plus récent (réel de préférence au prévisionnel de la même année), jusqu'à l'année en cours.
     *
     * @return array{year: int, amount: int, kind: string}|null
     */
    public function revenue(Member $member, CarbonImmutable $today): ?array
    {
        $revenue = MemberRevenue::query()
            ->where('member_id', $member->id)
            ->where('year', '<=', $today->year)
            ->orderByDesc('year')
            ->get()
            ->sortBy(static fn (MemberRevenue $row): string => sprintf('%05d-%d', 99999 - $row->year, $row->kind === RevenueKind::Actual ? 0 : 1))
            ->first();

        return $revenue === null ? null : ['year' => $revenue->year, 'amount' => $revenue->amount, 'kind' => $revenue->kind->value];
    }

    /**
     * Taux de recouvrement des impôts dus sur 12 mois : payé (plafonné au dû) / dû, échéances de paiement d'impôts
     * passées dans la période (une échéance du jour peut encore être réglée), hors annulées.
     *
     * @return array{due: int, paid: int, rate: float}|null
     */
    public function taxRecovery(Member $member, CarbonImmutable $from, CarbonImmutable $today): ?array
    {
        $instances = ObligationInstance::query()
            ->where('member_id', $member->id)
            ->where('category', ObligationCategory::Tax)
            ->where('kind', InstanceKind::Payment)
            ->where('status', '<>', InstanceStatus::Cancelled)
            ->whereDate('due_date', '>=', $from)
            ->whereDate('due_date', '<', $today)
            ->where('amount_due', '>', 0)
            ->get(['amount_due', 'amount_paid']);
        $due = (int) $instances->sum('amount_due');
        if ($due === 0) {
            return null;
        }
        $paid = (int) $instances->sum(static fn (ObligationInstance $instance): int => min($instance->amount_paid, (int) $instance->amount_due));

        return ['due' => $due, 'paid' => $paid, 'rate' => round($paid * 100 / $due, 2)];
    }

    /**
     * Déclarations faites dans les délais : déclarations arrivées à échéance dans la période, faites au plus tard
     * à leur date limite.
     *
     * @return array{due: int, on_time: int, rate: float}|null
     */
    public function onTimeFilings(Member $member, CarbonImmutable $from, CarbonImmutable $today): ?array
    {
        $instances = ObligationInstance::query()
            ->where('member_id', $member->id)
            ->where('kind', InstanceKind::Declaration)
            ->whereNotIn('status', [InstanceStatus::Cancelled, InstanceStatus::NotEstablished])
            ->whereDate('due_date', '>=', $from)
            ->whereDate('due_date', '<', $today)
            ->get(['due_date', 'done_at']);
        if ($instances->isEmpty()) {
            return null;
        }
        $onTime = $instances->filter(static fn (ObligationInstance $instance): bool => $instance->done_at !== null && $instance->done_at->lte($instance->due_date))->count();

        return ['due' => $instances->count(), 'on_time' => $onTime, 'rate' => round($onTime * 100 / $instances->count(), 2)];
    }

    /**
     * Honoraires à jour : aucune échéance d'honoraires impayée (RG-PAY-03).
     *
     * @return array{overdue: int, rate: float}
     */
    public function feesUpToDate(Member $member): array
    {
        $overdue = MemberCharge::query()
            ->where('member_id', $member->id)
            ->where('kind', ChargeKind::Fees)
            ->where('status', ChargeStatus::Overdue)
            ->count();

        return ['overdue' => $overdue, 'rate' => $overdue === 0 ? 100.0 : 0.0];
    }

    /**
     * Pièces de clôture remises à temps (F-OBL-08) : dernière campagne dont l'étape « pièces » est échue.
     *
     * @return array{fiscal_year: int, due: string, given: string|null, rate: float}|null
     */
    public function closingPiecesOnTime(Member $member, CarbonImmutable $today): ?array
    {
        $items = ClosingCampaignItem::query()->with('campaign')->where('member_id', $member->id)->get()
            ->sortByDesc(static fn (ClosingCampaignItem $item): int => $item->campaign->fiscal_year);
        foreach ($items as $item) {
            $step = collect($item->campaign->steps)->firstWhere('code', ClosingStep::Pieces->value);
            if (! is_array($step)) {
                continue;
            }
            $due = CarbonImmutable::parse($step['due'])->startOfDay();
            if ($due->gte($today)) {
                continue;
            }
            $given = $item->step_pieces_at;
            $onTime = $given !== null && CarbonImmutable::parse($given)->lte($due);

            return ['fiscal_year' => $item->campaign->fiscal_year, 'due' => $due->toDateString(), 'given' => $given?->toDateString(), 'rate' => $onTime ? 100.0 : 0.0];
        }

        return null;
    }
}
