<?php

namespace App\Domain\Banking\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Banking\Enums\BankingPieceStatus;
use App\Domain\Banking\Enums\PieceSource;
use App\Domain\Documents\Models\File;
use App\Domain\Members\Models\Member;
use App\Support\Tenancy\BelongsToOrganization;
use Carbon\CarbonInterface;
use Database\Factories\BankingPieceFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pièce déposée d'un dossier bancaire (F-BNK-02) : fichier, date de délivrance ou exercice (états financiers),
 * expiration calculée (RG-BNK-02). Une seule par dossier et par type de pièce ; un nouveau dépôt la remplace.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property string $piece_type_id
 * @property string|null $file_id
 * @property PieceSource $source
 * @property BankingPieceStatus $status
 * @property CarbonInterface|null $issued_on
 * @property int|null $fiscal_year
 * @property CarbonInterface|null $expires_at
 * @property string|null $uploaded_by
 * @property-read BankingPieceType $pieceType
 * @property-read File|null $file
 * @property-read Member $member
 */
class BankingPiece extends Model
{
    /** @use HasFactory<BankingPieceFactory> */
    use Auditable, BelongsToOrganization, HasFactory, HasUlids;

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => PieceSource::class,
            'status' => BankingPieceStatus::class,
            'issued_on' => 'immutable_date',
            'fiscal_year' => 'integer',
            'expires_at' => 'immutable_date',
        ];
    }

    /**
     * @return BelongsTo<BankingPieceType, $this>
     */
    public function pieceType(): BelongsTo
    {
        return $this->belongsTo(BankingPieceType::class, 'piece_type_id');
    }

    /**
     * @return BelongsTo<File, $this>
     */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    protected static function newFactory(): BankingPieceFactory
    {
        return BankingPieceFactory::new();
    }
}
