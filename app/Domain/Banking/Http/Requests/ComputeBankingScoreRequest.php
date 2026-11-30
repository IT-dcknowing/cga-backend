<?php

namespace App\Domain\Banking\Http\Requests;

use App\Domain\Banking\Enums\BankOpinion;
use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Http\Requests\Concerns\RouteBankingMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/cga/members/{member}/banking/score : « Recalculer le score » (F-BNK-03) avec le niveau de conformité
 * déclaré par le CGA (sélecteur) et l'avis bancaire saisi après échange avec la banque (nul : sans avis).
 */
class ComputeBankingScoreRequest extends FormRequest
{
    use RouteBankingMember;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'compliance_level' => ['required', 'string', Rule::enum(ComplianceLevel::class)],
            'bank_opinion' => ['present', 'nullable', 'string', Rule::enum(BankOpinion::class)],
        ];
    }

    public function complianceLevel(): ComplianceLevel
    {
        return ComplianceLevel::from((string) $this->validated('compliance_level'));
    }

    public function bankOpinion(): ?BankOpinion
    {
        $opinion = $this->validated('bank_opinion');

        return is_string($opinion) ? BankOpinion::from($opinion) : null;
    }
}
