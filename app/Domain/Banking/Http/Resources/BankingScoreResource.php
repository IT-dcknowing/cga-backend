<?php

namespace App\Domain\Banking\Http\Resources;

use App\Domain\Banking\Models\BankingScore;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Score de bancabilité historisé (F-BNK-03, RG-BNK-04) : note sur 100, lettre, niveau de conformité et avis bancaire
 * saisis, détail des critères et sous-critères avec leurs libellés, version du paramétrage utilisé.
 *
 * @property BankingScore $resource
 */
class BankingScoreResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $score = $this->resource;
        $criteria = [];
        foreach ((array) ($score->details['criteria'] ?? []) as $key => $criterion) {
            $sub = [];
            foreach ((array) ($criterion['sub'] ?? []) as $subKey => $detail) {
                $sub[] = ['key' => $subKey, 'label' => (string) __("banking.sub.{$subKey}"), ...(array) $detail];
            }
            $criteria[] = [
                'key' => $key,
                'label' => (string) __("banking.criteria.{$key}"),
                'weight' => $criterion['weight'] ?? 0,
                'score' => $criterion['score'] ?? 0,
                'points' => $criterion['points'] ?? 0,
                'value' => $criterion['value'] ?? null,
                'sub' => $sub,
            ];
        }

        return [
            'id' => $score->id,
            'score' => $score->score,
            'grade' => $score->grade->value,
            'grade_label' => $score->grade->label(),
            'compliance_level' => $score->compliance_level->value,
            'compliance_level_label' => $score->compliance_level->label(),
            'bank_opinion' => $score->bank_opinion?->value,
            'bank_opinion_label' => $score->bank_opinion?->label() ?? (string) __('banking.no_opinion'),
            'computed_at' => $score->computed_at->toIso8601ZuluString(),
            'criteria' => $criteria,
            'period' => $score->details['period'] ?? null,
            'settings_version' => $score->details['settings']['settings_version'] ?? null,
        ];
    }
}
