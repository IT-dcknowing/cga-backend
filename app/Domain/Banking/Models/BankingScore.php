<?php

namespace App\Domain\Banking\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Banking\Enums\BankOpinion;
use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Enums\Grade;
use App\Domain\Members\Models\Member;
use App\Support\Tenancy\BelongsToOrganization;
use Carbon\CarbonInterface;
use Database\Factories\BankingScoreFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Score de bancabilité historisé (F-BNK-03, RG-BNK-04) : note sur 100, lettre, détail des 4 critères et de leurs
 * sous-critères, paramétrage utilisé (dont settings.version), avis bancaire et niveau de conformité saisis.
 * Jamais modifié : un recalcul crée un nouveau score.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property int $score
 * @property Grade $grade
 * @property array<string, mixed> $details
 * @property BankOpinion|null $bank_opinion
 * @property ComplianceLevel $compliance_level
 * @property string|null $computed_by
 * @property CarbonInterface $computed_at
 * @property-read Member $member
 */
class BankingScore extends Model
{
    /** @use HasFactory<BankingScoreFactory> */
    use Auditable, BelongsToOrganization, HasFactory, HasUlids;

    public $timestamps = false;

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'grade' => Grade::class,
            'details' => 'array',
            'bank_opinion' => BankOpinion::class,
            'compliance_level' => ComplianceLevel::class,
            'computed_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    protected static function newFactory(): BankingScoreFactory
    {
        return BankingScoreFactory::new();
    }
}
