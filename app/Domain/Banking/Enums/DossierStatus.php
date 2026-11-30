<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * État du dossier bancaire (RG-BNK-02) : complet, incomplet (pièce obligatoire manquante), pièces expirées.
 */
enum DossierStatus: string
{
    use HasLabel;

    case Complete = 'complete';
    case Incomplete = 'incomplete';
    case Expired = 'expired';
}
