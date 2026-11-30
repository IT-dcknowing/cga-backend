<?php

namespace App\Domain\Banking\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Banking\Enums\ConsentMethod;
use App\Domain\Documents\Models\File;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Models\User;
use App\Support\Tenancy\BelongsToOrganization;
use Carbon\CarbonInterface;
use Database\Factories\BankingConsentFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Consentement d'un adhérent à la constitution de son dossier bancaire (RG-BNK-01) : en ligne par son accès
 * principal, ou par écrit (accord signé déposé par le CGA). Il garde le texte accepté ; un retrait gèle le
 * dossier sans effacer l'historique (décision 0022).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property ConsentMethod $method
 * @property string|null $given_by_user_id
 * @property string $recorded_by_user_id
 * @property string|null $proof_file_id
 * @property string $consent_text
 * @property string $consent_text_sha256
 * @property CarbonInterface $given_at
 * @property CarbonInterface|null $withdrawn_at
 * @property string|null $withdrawn_by_user_id
 * @property-read Member $member
 * @property-read File|null $proofFile
 * @property-read User|null $givenBy
 * @property-read User $recordedBy
 */
class BankingConsent extends Model
{
    /** @use HasFactory<BankingConsentFactory> */
    use Auditable, BelongsToOrganization, HasFactory, HasUlids;

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'method' => ConsentMethod::class,
            'given_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->withdrawn_at === null;
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<File, $this>
     */
    public function proofFile(): BelongsTo
    {
        return $this->belongsTo(File::class, 'proof_file_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function givenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    protected static function newFactory(): BankingConsentFactory
    {
        return BankingConsentFactory::new();
    }
}
