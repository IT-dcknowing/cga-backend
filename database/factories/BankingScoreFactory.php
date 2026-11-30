<?php

namespace Database\Factories;

use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Enums\Grade;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Members\Models\Member;
use App\Support\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * Score bancaire de test : 70 / B, conforme, sans avis bancaire.
 *
 * @extends Factory<BankingScore>
 */
class BankingScoreFactory extends Factory
{
    protected $model = BankingScore::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory()->active(),
            'organization_id' => fn (array $attributes): string => (string) Tenancy::bypass(static fn () => Member::query()->whereKey($attributes['member_id'])->value('organization_id'), 'Fabrique de test : centre du dossier.'),
            'score' => 70,
            'grade' => Grade::B,
            'details' => ['criteria' => [], 'settings' => ['settings_version' => 0]],
            'bank_opinion' => null,
            'compliance_level' => ComplianceLevel::Compliant,
            'computed_at' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        return Tenancy::bypass(fn () => parent::create($attributes, $parent), 'Fabrique de test : score bancaire.');
    }
}
