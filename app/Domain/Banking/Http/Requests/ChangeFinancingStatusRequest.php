<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Members\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * PUT /api/v1/cga/banking/requests/{financingRequest}/status : changement de statut d'une demande avec son motif
 * (F-BNK-05). La demande est cherchée dans le centre de l'espace actif.
 */
class ChangeFinancingStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manageDossier', [BankingConsent::class, Member::query()->findOrFail($this->financingRequest()->member_id)]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::enum(FinancingStatus::class)],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    /**
     * @throws AuthorizationException route sans demande
     */
    public function financingRequest(): FinancingRequest
    {
        $request = $this->route('financingRequest');

        return $request instanceof FinancingRequest ? $request : throw new AuthorizationException;
    }

    public function status(): FinancingStatus
    {
        return FinancingStatus::from((string) $this->validated('status'));
    }

    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
