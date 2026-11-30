<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Http\Requests\Concerns\RouteBankingMember;
use Illuminate\Foundation\Http\FormRequest;

/**
 * DELETE /api/v1/cga/members/{member}/banking/consent : retrait du consentement reçu par le CGA (RG-BNK-01) ; le
 * dossier est gelé.
 */
class WithdrawConsentRequest extends FormRequest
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
