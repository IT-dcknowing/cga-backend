<?php

namespace Database\Factories;

use App\Domain\Banking\Enums\BankAgreementStatus;
use App\Domain\Banking\Models\Bank;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Banque de test : sous convention réseau (sans organisation), convention signée.
 *
 * @extends Factory<Bank>
 */
class BankFactory extends Factory
{
    protected $model = Bank::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => null,
            'name' => 'Banque Démo '.$this->faker->unique()->numberBetween(1, 999999),
            'agreement_status' => BankAgreementStatus::Signed,
            'offers' => null,
            'active' => true,
        ];
    }
}
