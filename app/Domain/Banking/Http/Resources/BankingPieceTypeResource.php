<?php

namespace App\Domain\Banking\Http\Resources;

use App\Domain\Banking\Models\BankingPieceType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pièce du paramétrage (F-BNK-08, RG-BNK-03) : libellé, catégorie, obligatoire, validité en mois ou millésime,
 * source automatique, active, ordre.
 *
 * @property BankingPieceType $resource
 */
class BankingPieceTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $type = $this->resource;

        return [
            'id' => $type->id,
            'code' => $type->code,
            'label' => $type->label,
            'category' => $type->category,
            'category_label' => (string) __("banking.categories.{$type->category}"),
            'mandatory' => $type->mandatory,
            'validity_months' => $type->validity_months,
            'vintage_offset' => $type->vintage_offset,
            'automatic' => $type->automatic_source !== null,
            'active' => $type->active,
            'sort_order' => $type->sort_order,
        ];
    }
}
