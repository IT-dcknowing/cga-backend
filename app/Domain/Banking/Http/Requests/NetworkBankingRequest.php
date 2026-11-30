<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Models\BankingConsent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * Lecture de la liste des pièces et « Recalculer tous les scores » (F-BNK-08, RG-BNK-04) : Présidente et
 * gestionnaire du CNCGA.
 */
class NetworkBankingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manageNetwork', BankingConsent::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }
}
