<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingPieceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * POST et PUT /api/v1/network/banking/piece-types : liste des pièces du dossier bancaire (F-BNK-08, RG-BNK-03) —
 * libellé, catégorie, obligatoire ou non, durée de validité en mois (vide : sans expiration), active à la
 * modification, ordre d'affichage.
 */
class SaveBankingPieceTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manageNetwork', BankingConsent::class);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $updating = $this->route('bankingPieceType') !== null;

        return [
            'label' => ['required', 'string', 'max:200'],
            'category' => ['required', 'string', Rule::in(BankingPieceType::CATEGORIES)],
            'mandatory' => ['required', 'boolean'],
            'validity_months' => ['present', 'nullable', 'integer', 'min:1', 'max:120'],
            'active' => [$updating ? 'required' : 'prohibited', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:32000'],
        ];
    }

    /**
     * @return array{label: string, category: string, mandatory: bool, validity_months: int|null, active?: bool, sort_order?: int|null}
     */
    public function payload(): array
    {
        $validity = $this->validated('validity_months');
        $data = [
            'label' => (string) $this->validated('label'),
            'category' => (string) $this->validated('category'),
            'mandatory' => (bool) $this->validated('mandatory'),
            'validity_months' => $validity === null ? null : (int) $validity,
        ];
        if ($this->route('bankingPieceType') !== null) {
            $data['active'] = (bool) $this->validated('active');
        }
        if ($this->has('sort_order')) {
            $data['sort_order'] = (int) $this->validated('sort_order');
        }

        return $data;
    }
}
