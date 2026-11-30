<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Models\BankingConsent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/v1/member/banking : « Ma bancabilité » (F-BNK-07).
 */
class ShowOwnBankingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewOwn', BankingConsent::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }
}
