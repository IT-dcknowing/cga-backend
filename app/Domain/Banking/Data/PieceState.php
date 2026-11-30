<?php

namespace App\Domain\Banking\Data;

use App\Domain\Banking\Enums\BankingPieceStatus;
use App\Domain\Banking\Enums\PieceSource;
use App\Domain\Banking\Models\BankingPiece;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Documents\Models\File;
use Carbon\CarbonInterface;

/**
 * État d'une pièce du dossier bancaire à une date (F-BNK-02, RG-BNK-02) : pièce déposée, ou établie par la
 * plateforme (attestation d'adhésion, fiche de conformité), ou manquante ; disponible, manquante ou expirée.
 */
final readonly class PieceState
{
    public function __construct(
        public BankingPieceType $type,
        public PieceSource $source,
        public BankingPieceStatus $status,
        public ?BankingPiece $piece = null,
        public ?File $file = null,
        public ?CarbonInterface $issuedOn = null,
        public ?int $fiscalYear = null,
        public ?CarbonInterface $expiresAt = null,
    ) {}

    public function available(): bool
    {
        return $this->status === BankingPieceStatus::Available;
    }
}
