<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * Statut de la convention d'une banque partenaire (F-BNK-04).
 */
enum BankAgreementStatus: string
{
    use HasLabel;

    case Signed = 'signed';
    case Negotiating = 'negotiating';
    case ToApproach = 'to_approach';
}
