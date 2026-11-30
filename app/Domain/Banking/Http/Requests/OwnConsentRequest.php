<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Models\BankingConsent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * POST et DELETE /api/v1/member/banking/consent : l'adhérent donne son accord en ligne après avoir lu le texte (case
 * cochée), ou le retire (RG-BNK-01) ; accès principal seulement (member.banking.consent, verrouillée).
 */
class OwnConsentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('consentOwn', BankingConsent::class);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return $this->isMethod('post') ? ['accepted' => ['required', 'accepted']] : [];
    }
}
