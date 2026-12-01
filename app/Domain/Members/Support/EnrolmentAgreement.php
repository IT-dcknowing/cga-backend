<?php

namespace App\Domain\Members\Support;

use App\Domain\Organizations\Enums\AgreementStatus;
use App\Domain\Organizations\Models\Organization;
use App\Support\Http\Exceptions\BusinessRuleException;

/**
 * Agrément du centre exigé pour toute entrée au portefeuille CGA (RG-ORG-03) : inscription, validation de
 * l'adhésion, import d'un portefeuille, bascule depuis le Cabinet. Tant que l'agrément n'est pas accordé
 * (en cours, ou retiré), le centre n'inscrit aucun adhérent au portefeuille CGA ; le portefeuille Cabinet
 * n'en dépend pas. Le serveur refait ce contrôle quel que soit l'écran (02-TRD §6.7).
 */
class EnrolmentAgreement
{
    public function granted(string $organizationId): bool
    {
        return Organization::query()
            ->whereKey($organizationId)
            ->where('agreement_status', AgreementStatus::Granted)
            ->exists();
    }

    /**
     * @throws BusinessRuleException agreement_not_granted
     */
    public function assertGranted(string $organizationId): void
    {
        if (! $this->granted($organizationId)) {
            throw new BusinessRuleException('agreement_not_granted');
        }
    }
}
