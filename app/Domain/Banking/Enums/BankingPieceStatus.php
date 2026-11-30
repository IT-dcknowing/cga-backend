<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * Statut d'une pièce du dossier bancaire (RG-BNK-02) : disponible, manquante, expirée.
 */
enum BankingPieceStatus: string
{
    use HasLabel;

    case Available = 'available';
    case Missing = 'missing';
    case Expired = 'expired';
}
