<?php

namespace App\Domain\Banking\Http\Controllers;

use App\Domain\Banking\Actions\SetBankingEnabled;
use App\Domain\Banking\Http\Requests\SetBankingEnabledRequest;
use App\Domain\Organizations\Http\Resources\OrganizationResource;
use App\Domain\Organizations\Models\Organization;
use App\Support\Http\BaseApiController;
use Illuminate\Http\JsonResponse;

/**
 * Activation de la bancabilité d'un CGA (RG-BNK-00) depuis la fiche du CGA (CNCGA) ou l'espace plateforme.
 */
class OrganizationBankingController extends BaseApiController
{
    public function update(SetBankingEnabledRequest $request, Organization $organization, SetBankingEnabled $action): OrganizationResource|JsonResponse
    {
        return $this->handle(function () use ($request, $organization, $action): OrganizationResource {
            $updated = $action->execute($organization, $request->enabled());
            $this->logSubject($updated);

            return new OrganizationResource($updated->load(['regionalDirectorate', 'statusEvents.actor', 'manager.user']));
        }, action: 'organizations.banking.update');
    }
}
