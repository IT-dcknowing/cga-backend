<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Http\Requests\Concerns\RouteBankingMember;
use App\Domain\Banking\Models\Bank;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/cga/members/{member}/banking/requests : « + Nouvelle demande » (F-BNK-05) — banque du réseau ou
 * partenaire local du centre, objet, montant en F CFA, date de la demande.
 */
class StoreFinancingRequestRequest extends FormRequest
{
    use RouteBankingMember;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(TenantContext $context): array
    {
        return [
            'bank_id' => ['required', 'string', 'size:26', static function (string $attribute, mixed $value, Closure $fail) use ($context): void {
                if (! Bank::query()->visibleTo($context->organizationId())->whereKey((string) $value)->exists()) {
                    $fail(__('validation.exists', ['attribute' => $attribute]));
                }
            }],
            'purpose' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'requested_on' => ['required', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array{bank: Bank, purpose: string, amount: int, requested_on: CarbonImmutable}
     */
    public function payload(TenantContext $context): array
    {
        return [
            'bank' => Bank::query()->visibleTo($context->organizationId())->findOrFail((string) $this->validated('bank_id')),
            'purpose' => (string) $this->validated('purpose'),
            'amount' => (int) $this->validated('amount'),
            'requested_on' => CarbonImmutable::parse((string) $this->validated('requested_on')),
        ];
    }
}
