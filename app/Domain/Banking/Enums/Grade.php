<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * Note de bancabilité (F-BNK-03) : A, B ou C selon les seuils paramétrés.
 */
enum Grade: string
{
    use HasLabel;

    case A = 'A';
    case B = 'B';
    case C = 'C';
}
