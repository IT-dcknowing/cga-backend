<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Enums\PieceSource;
use App\Domain\Banking\Models\BankingPiece;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Models\Membership;
use App\Support\Files\StorageService;
use App\Support\Http\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Dépôt d'une pièce du dossier bancaire (F-BNK-02, RG-BNK-02) : consentement en cours exigé (RG-BNK-01) ; date de
 * délivrance pour une pièce à durée de validité (expiration calculée), exercice pour les états financiers
 * (millésime). Un nouveau dépôt remplace le précédent, dont le fichier reste conservé. Les pièces établies par la
 * plateforme (attestation d'adhésion, fiche de conformité) ne se déposent pas.
 */
class StoreBankingPiece
{
    public function __construct(
        private readonly BankingDossier $dossier,
        private readonly StorageService $storage,
    ) {}

    /**
     * @throws BusinessRuleException member_closed, banking_consent_required, banking_piece_automatic, banking_piece_inactive
     */
    public function execute(Member $member, BankingPieceType $type, UploadedFile $upload, ?CarbonImmutable $issuedOn, ?int $fiscalYear, Membership $actor): BankingPiece
    {
        return DB::transaction(function () use ($member, $type, $upload, $issuedOn, $fiscalYear, $actor): BankingPiece {
            $member = Member::query()->lockForUpdate()->findOrFail($member->id);
            $this->dossier->ensureOpen($member);
            $this->dossier->ensureConsent($member);
            if ($type->automatic_source !== null) {
                throw new BusinessRuleException('banking_piece_automatic');
            }
            if (! $type->active) {
                throw new BusinessRuleException('banking_piece_inactive');
            }

            $file = $this->storage->storeUpload($upload, 'banking', $member->organization_id, $actor->user_id);
            $piece = BankingPiece::query()->where('member_id', $member->id)->where('piece_type_id', $type->id)->lockForUpdate()->first() ?? new BankingPiece;
            $piece->organization_id = $member->organization_id;
            $piece->member_id = $member->id;
            $piece->piece_type_id = $type->id;
            $piece->file_id = $file->id;
            $piece->source = PieceSource::Upload;
            $piece->issued_on = $issuedOn;
            $piece->fiscal_year = $type->vintage_offset === null ? null : $fiscalYear;
            $piece->expires_at = $this->dossier->expiresAt($type, $issuedOn);
            $piece->status = $this->dossier->pieceStatus($type, $piece->expires_at, $piece->fiscal_year);
            $piece->uploaded_by = $actor->user_id;
            $piece->save();

            return $piece->load(['file', 'pieceType']);
        });
    }
}
