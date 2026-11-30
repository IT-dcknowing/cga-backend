<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Organizations\Models\Organization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * PUT /api/v1/{network|platform}/organizations/{organization}/banking : activer ou désactiver la bancabilité d'un
 * CGA (RG-BNK-00).
 */
class SetBankingEnabledRequest extends FormRequest
{
    public function authorize(): bool
    {
        $organization = $this->route('organization');

        return $organization instanceof Organization && Gate::allows('manageBanking', $organization);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
        ];
    }

    public function enabled(): bool
    {
        return (bool) $this->validated('enabled');
    }
}
