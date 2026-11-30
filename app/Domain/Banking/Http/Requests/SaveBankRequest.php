<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Enums\BankAgreementStatus;
use App\Domain\Banking\Models\Bank;
use App\Domain\Banking\Models\BankingConsent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * POST et PUT /api/v1/{cga|network}/banking/banks : banque partenaire (F-BNK-04) — nom, statut de la convention,
 * concours proposés ; actif ou non à la modification. Le CGA gère ses partenaires locaux, le CNCGA les banques sous
 * convention réseau.
 */
class SaveBankRequest extends FormRequest
{
    public function authorize(): bool
    {
        $bank = $this->route('bank');
        if ($this->routeIs('network.*')) {
            return Gate::allows('manageNetwork', BankingConsent::class) && ($bank === null || ($bank instanceof Bank && $bank->isNetwork()));
        }

        return $bank instanceof Bank ? Gate::allows('updateLocalBank', $bank) : Gate::allows('manageLocalBanks', BankingConsent::class);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'agreement_status' => ['required', 'string', Rule::enum(BankAgreementStatus::class)],
            'offers' => ['present', 'nullable', 'string', 'max:2000'],
            'active' => [$this->route('bank') === null ? 'prohibited' : 'required', 'boolean'],
        ];
    }

    /**
     * @return array{name: string, agreement_status: BankAgreementStatus, offers: string|null, active?: bool}
     */
    public function payload(): array
    {
        $offers = $this->validated('offers');
        $data = [
            'name' => (string) $this->validated('name'),
            'agreement_status' => BankAgreementStatus::from((string) $this->validated('agreement_status')),
            'offers' => is_string($offers) && trim($offers) !== '' ? $offers : null,
        ];
        if ($this->route('bank') !== null) {
            $data['active'] = (bool) $this->validated('active');
        }

        return $data;
    }
}
