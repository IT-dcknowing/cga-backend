<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Jobs\RecalculateBankingScores;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Users\Models\User;
use App\Support\Tenancy\Tenancy;

/**
 * « Recalculer tous les scores » (RG-BNK-04, APPFLOW §3.2) : lance en tâche de fond le recalcul des scores du réseau
 * avec le paramétrage en vigueur ; renvoie le nombre de dossiers concernés, sans aucune donnée nominative.
 */
class LaunchBankingRecalculation
{
    public function execute(User $launcher): int
    {
        $count = Tenancy::bypass(static fn (): int => BankingScore::query()
            // Comme le recalcul lui-même : jamais le score d'un adhérent supprimé (décision 0026).
            ->whereHas('member')
            ->whereIn('member_id', BankingConsent::query()->whereNull('withdrawn_at')->select('member_id'))
            ->distinct()
            ->count('member_id'), 'Recalcul des scores de bancabilité : nombre de dossiers du réseau (RG-BNK-04).');

        RecalculateBankingScores::dispatch($launcher->id);

        return $count;
    }
}
