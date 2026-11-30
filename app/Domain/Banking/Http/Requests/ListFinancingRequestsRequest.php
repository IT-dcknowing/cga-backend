<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Http\Requests\Concerns\RouteBankingMember;
use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/cga/members/{member}/banking/requests : demandes de financement du dossier (F-BNK-05).
 */
class ListFinancingRequestsRequest extends FormRequest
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
