<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Organizations\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Active ou désactive la bancabilité d'un CGA (RG-BNK-00) : décision du CNCGA ou de l'administrateur de la
 * plateforme, journalisée avec l'avant / après (Organization est Auditable). Désactiver masque le module sans
 * effacer les dossiers : une réactivation les retrouve.
 */
class SetBankingEnabled
{
    public function execute(Organization $organization, bool $enabled): Organization
    {
        return DB::transaction(function () use ($organization, $enabled): Organization {
            $organization = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $organization->banking_enabled = $enabled;
            $organization->save();

            return $organization;
        });
    }
}
