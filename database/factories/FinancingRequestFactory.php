<?php

namespace Database\Factories;

use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Banking\Models\Bank;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Models\User;
use App\Support\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * Demande de financement de test : 5 000 000 F auprès d'une banque du réseau, en préparation.
 *
 * @extends Factory<FinancingRequest>
 */
class FinancingRequestFactory extends Factory
{
    protected $model = FinancingRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory()->active(),
            'organization_id' => fn (array $attributes): string => (string) Tenancy::bypass(static fn () => Member::query()->whereKey($attributes['member_id'])->value('organization_id'), 'Fabrique de test : centre du dossier.'),
            'bank_id' => Bank::factory(),
            'purpose' => 'Fonds de roulement',
            'amount' => 5_000_000,
            'requested_on' => now()->toDateString(),
            'status' => FinancingStatus::Preparing,
            'decision_reason' => null,
            'file_document_id' => null,
            'created_by' => User::factory(),
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        return Tenancy::bypass(fn () => parent::create($attributes, $parent), 'Fabrique de test : demande de financement.');
    }
}
