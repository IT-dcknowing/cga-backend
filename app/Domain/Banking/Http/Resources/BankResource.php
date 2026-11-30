<?php

namespace App\Domain\Banking\Http\Resources;

use App\Domain\Banking\Models\Bank;
use App\Domain\Banking\Models\BankingConsent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * Banque partenaire (F-BNK-04) : nom, statut de la convention, concours proposés, banque du réseau ou partenaire
 * local, active ou non ; modifiable par l'espace qui la gère.
 *
 * @property Bank $resource
 */
class BankResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $bank = $this->resource;
        $network = $request->routeIs('network.*');

        return [
            'id' => $bank->id,
            'name' => $bank->name,
            'agreement_status' => $bank->agreement_status->value,
            'agreement_status_label' => $bank->agreement_status->label(),
            'offers' => $bank->offers,
            'active' => $bank->active,
            'scope' => $bank->isNetwork() ? 'network' : 'local',
            'can' => [
                'update' => $network
                    ? $bank->isNetwork() && Gate::allows('manageNetwork', BankingConsent::class)
                    : ! $bank->isNetwork() && Gate::allows('updateLocalBank', $bank),
            ],
        ];
    }
}
