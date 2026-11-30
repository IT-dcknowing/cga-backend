<?php

namespace App\Domain\Banking\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Members\Models\Member;
use App\Support\Tenancy\BelongsToOrganization;
use Carbon\CarbonInterface;
use Database\Factories\FinancingRequestFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Demande de financement d'un adhérent auprès d'une banque (F-BNK-05) : objet, montant, date, statut et motif de
 * chaque changement de statut, dossier PDF remis (F-BNK-06).
 *
 * @property string $id
 * @property string $organization_id
 * @property string $member_id
 * @property string $bank_id
 * @property string $purpose
 * @property int $amount
 * @property CarbonInterface $requested_on
 * @property FinancingStatus $status
 * @property string|null $decision_reason
 * @property string|null $file_document_id
 * @property string $created_by
 * @property-read Bank $bank
 * @property-read Member $member
 * @property-read GeneratedDocument|null $fileDocument
 */
class FinancingRequest extends Model
{
    /** @use HasFactory<FinancingRequestFactory> */
    use Auditable, BelongsToOrganization, HasFactory, HasUlids;

    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'requested_on' => 'immutable_date',
            'status' => FinancingStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Bank, $this>
     */
    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<GeneratedDocument, $this>
     */
    public function fileDocument(): BelongsTo
    {
        return $this->belongsTo(GeneratedDocument::class, 'file_document_id');
    }

    protected static function newFactory(): FinancingRequestFactory
    {
        return FinancingRequestFactory::new();
    }
}
