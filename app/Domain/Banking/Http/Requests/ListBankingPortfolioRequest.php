<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Enums\Grade;
use App\Domain\Banking\Models\BankingConsent;
use App\Support\Config\SettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * GET /api/v1/cga/banking : portefeuille bancaire du centre (APPFLOW §4.4) — dossiers qui ont eu un consentement,
 * recherche (raison sociale, NCC), note, consentement en cours ou retiré ; tri limité à une liste blanche.
 */
class ListBankingPortfolioRequest extends FormRequest
{
    public const SORTS = ['company_name', '-company_name', 'score', '-score'];

    public function authorize(): bool
    {
        return Gate::allows('viewPortfolio', BankingConsent::class);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(SettingsService $settings): array
    {
        return [
            'filter.search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter.grade' => ['sometimes', 'nullable', 'string', Rule::enum(Grade::class)],
            'filter.consent' => ['sometimes', 'nullable', 'string', Rule::in(['active', 'withdrawn'])],
            'sort' => ['sometimes', 'string', Rule::in(self::SORTS)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.(int) $settings->get('pagination.max')],
        ];
    }

    public function search(): ?string
    {
        $search = $this->validated('filter.search');

        return is_string($search) && trim($search) !== '' ? trim($search) : null;
    }

    public function grade(): ?Grade
    {
        $grade = $this->validated('filter.grade');

        return is_string($grade) ? Grade::from($grade) : null;
    }

    public function consent(): ?string
    {
        $consent = $this->validated('filter.consent');

        return is_string($consent) ? $consent : null;
    }

    public function sort(): string
    {
        return (string) ($this->validated('sort') ?? 'company_name');
    }

    public function perPage(SettingsService $settings): int
    {
        return (int) ($this->validated('per_page') ?? $settings->get('pagination.default'));
    }
}
