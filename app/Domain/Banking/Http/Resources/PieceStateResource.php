<?php

namespace App\Domain\Banking\Http\Resources;

use App\Domain\Banking\Data\PieceState;
use App\Support\Files\StorageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pièce du dossier bancaire à la date du jour (F-BNK-02, RG-BNK-02) : type, source, état, dates, fichier déposé
 * (lien signé, pour le CGA seulement).
 *
 * @property PieceState $resource
 */
class PieceStateResource extends JsonResource
{
    public function __construct(PieceState $state, private readonly bool $withFile = true)
    {
        parent::__construct($state);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $state = $this->resource;

        return [
            'type' => (new BankingPieceTypeResource($state->type))->toArray($request),
            'source' => $state->source->value,
            'source_label' => $state->source->label(),
            'status' => $state->status->value,
            'status_label' => $state->status->label(),
            'issued_on' => $state->issuedOn?->toDateString(),
            'fiscal_year' => $state->fiscalYear,
            'expires_at' => $state->expiresAt?->toDateString(),
            'file' => ! $this->withFile || $state->file === null ? null : [
                'id' => $state->file->id,
                'name' => $state->file->original_name,
                'mime_type' => $state->file->mime_type,
                'url' => app(StorageService::class)->temporaryUrl($state->file),
            ],
        ];
    }
}
