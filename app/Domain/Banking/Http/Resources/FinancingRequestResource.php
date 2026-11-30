<?php

namespace App\Domain\Banking\Http\Resources;

use App\Domain\Banking\Models\FinancingRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Demande de financement (F-BNK-05) : banque, objet, montant, date, statut et dernier motif, dossier PDF remis.
 *
 * @property FinancingRequest $resource
 */
class FinancingRequestResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $financing = $this->resource;

        return [
            'id' => $financing->id,
            'bank' => ['id' => $financing->bank->id, 'name' => $financing->bank->name],
            'purpose' => $financing->purpose,
            'amount' => $financing->amount,
            'requested_on' => $financing->requested_on->toDateString(),
            'status' => $financing->status->value,
            'status_label' => $financing->status->label(),
            'decision_reason' => $financing->decision_reason,
            'file_document_id' => $financing->file_document_id,
        ];
    }
}
