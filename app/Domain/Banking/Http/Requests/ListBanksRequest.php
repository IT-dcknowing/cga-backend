<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Models\BankingConsent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/v1/{cga|network}/banking/banks : banques du réseau (lecture pour un CGA) et partenaires locaux du centre ;
 * le CNCGA ne voit que les banques sous convention réseau.
 */
class ListBanksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->routeIs('network.*')
            ? Gate::allows('manageNetwork', BankingConsent::class)
            : Gate::allows('manageLocalBanks', BankingConsent::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }
}
