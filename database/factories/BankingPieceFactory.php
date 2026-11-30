<?php

namespace Database\Factories;

use App\Domain\Banking\Enums\BankingPieceStatus;
use App\Domain\Banking\Enums\PieceSource;
use App\Domain\Banking\Models\BankingPiece;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Members\Models\Member;
use App\Support\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * Pièce de dossier bancaire de test, établie automatiquement (sans fichier) et disponible ; les dépôts de
 * fichier passent par l'API dans les tests.
 *
 * @extends Factory<BankingPiece>
 */
class BankingPieceFactory extends Factory
{
    protected $model = BankingPiece::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory()->active(),
            'organization_id' => fn (array $attributes): string => (string) Tenancy::bypass(static fn () => Member::query()->whereKey($attributes['member_id'])->value('organization_id'), 'Fabrique de test : centre du dossier.'),
            'piece_type_id' => BankingPieceType::factory(),
            'file_id' => null,
            'source' => PieceSource::Automatic,
            'status' => BankingPieceStatus::Available,
            'issued_on' => null,
            'fiscal_year' => null,
            'expires_at' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        return Tenancy::bypass(fn () => parent::create($attributes, $parent), 'Fabrique de test : pièce bancaire.');
    }
}
