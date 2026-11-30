<?php

namespace App\Domain\Banking\Models;

use App\Domain\Audit\Concerns\Auditable;
use Database\Factories\BankingPieceTypeFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Pièce du dossier bancaire, paramétrée pour tout le réseau par le CNCGA (F-BNK-02, RG-BNK-03) : obligatoire ou
 * non, durée de validité en mois ou millésime des états financiers (vintage_offset : 1 pour N-1, 2 pour N-2),
 * source automatique (attestation d'adhésion, fiche de conformité). Donnée nationale, sans organisation.
 *
 * @property string $id
 * @property string $code
 * @property string $label
 * @property string $category
 * @property bool $mandatory
 * @property int|null $validity_months
 * @property int|null $vintage_offset
 * @property string|null $automatic_source
 * @property bool $active
 * @property int $sort_order
 */
class BankingPieceType extends Model
{
    /** @use HasFactory<BankingPieceTypeFactory> */
    use Auditable, HasFactory, HasUlids;

    public const AUTOMATIC_SOURCES = ['membership_certificate', 'compliance'];

    public const CATEGORIES = ['legal', 'membership', 'accounting', 'compliance', 'financial', 'banking'];

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mandatory' => 'boolean',
            'validity_months' => 'integer',
            'vintage_offset' => 'integer',
            'active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function newFactory(): BankingPieceTypeFactory
    {
        return BankingPieceTypeFactory::new();
    }
}
