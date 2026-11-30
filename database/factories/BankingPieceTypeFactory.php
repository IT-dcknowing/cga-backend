<?php

namespace Database\Factories;

use App\Domain\Banking\Models\BankingPieceType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Pièce du dossier bancaire de test : obligatoire, sans expiration.
 *
 * @extends Factory<BankingPieceType>
 */
class BankingPieceTypeFactory extends Factory
{
    protected $model = BankingPieceType::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'piece_'.Str::lower(Str::random(8)),
            'label' => 'Pièce de test',
            'category' => 'legal',
            'mandatory' => true,
            'validity_months' => null,
            'vintage_offset' => null,
            'automatic_source' => null,
            'active' => true,
            'sort_order' => 100,
        ];
    }
}
