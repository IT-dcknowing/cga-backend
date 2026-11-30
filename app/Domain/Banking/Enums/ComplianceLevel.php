<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * Niveau de conformité déclaré par le CGA (F-BNK-03, grille paramétrable).
 */
enum ComplianceLevel: string
{
    use HasLabel;

    case Compliant = 'compliant';
    case Partial = 'partial';
    case NonCompliant = 'non_compliant';
}
