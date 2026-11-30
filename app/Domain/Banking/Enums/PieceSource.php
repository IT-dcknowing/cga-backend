<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * Origine d'une pièce du dossier bancaire : déposée, ou établie automatiquement par la plateforme.
 */
enum PieceSource: string
{
    use HasLabel;

    case Upload = 'upload';
    case Automatic = 'automatic';
}
