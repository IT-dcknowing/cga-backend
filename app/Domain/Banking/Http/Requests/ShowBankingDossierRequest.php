<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Http\Requests\Concerns\RouteBankingMember;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/cga/members/{member}/banking : onglet « Bancabilité » du dossier (F-BNK-01 à 06).
 */
class ShowBankingDossierRequest extends FormRequest
{
    use RouteBankingMember;

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }
}
