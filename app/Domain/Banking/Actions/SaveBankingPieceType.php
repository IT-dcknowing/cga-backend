<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Models\BankingPieceType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Liste des pièces du dossier bancaire (F-BNK-08, RG-BNK-03), commune au réseau : ajout, libellé, catégorie,
 * obligatoire ou non, durée de validité en mois ou millésime, désactivation (une pièce ne se supprime pas : les
 * dépôts passés la gardent). Le code est fixé par le serveur à la création ; la source automatique d'une pièce
 * établie par la plateforme ne change pas. Avant / après tracé (RG-BNK-05).
 */
class SaveBankingPieceType
{
    /**
     * @param  array{label: string, category: string, mandatory: bool, validity_months: int|null, vintage_offset?: int|null, active?: bool, sort_order?: int|null}  $data
     */
    public function execute(?BankingPieceType $type, array $data): BankingPieceType
    {
        return DB::transaction(function () use ($type, $data): BankingPieceType {
            if ($type === null) {
                $type = new BankingPieceType;
                $type->code = $this->code($data['label']);
                $type->automatic_source = null;
                $type->active = true;
                $type->sort_order = (int) BankingPieceType::query()->max('sort_order') + 10;
            } else {
                $type = BankingPieceType::query()->lockForUpdate()->findOrFail($type->id);
            }
            $type->label = $data['label'];
            $type->category = $data['category'];
            $type->mandatory = $data['mandatory'];
            $type->validity_months = $data['validity_months'];
            if (array_key_exists('vintage_offset', $data)) {
                $type->vintage_offset = $data['vintage_offset'];
            }
            if ($type->validity_months !== null) {
                $type->vintage_offset = null;
            }
            if (array_key_exists('active', $data)) {
                $type->active = $data['active'];
            }
            if (isset($data['sort_order'])) {
                $type->sort_order = $data['sort_order'];
            }
            $type->save();

            return $type;
        });
    }

    /**
     * Code unique tiré du libellé : « Attestation de domiciliation » → attestation_de_domiciliation(_2…).
     */
    private function code(string $label): string
    {
        $base = Str::limit(Str::slug($label, '_'), 34, '') ?: 'piece';
        $code = $base;
        $suffix = 2;
        while (BankingPieceType::query()->where('code', $code)->exists()) {
            $code = $base.'_'.$suffix++;
        }

        return $code;
    }
}
