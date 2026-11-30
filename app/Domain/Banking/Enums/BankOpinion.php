<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * Avis bancaire saisi par le CGA après échange avec la banque (F-BNK-03) ; sans avis : valeur nulle.
 */
enum BankOpinion: string
{
    use HasLabel;

    case Favorable = 'favorable';
    case Reserved = 'reserved';
    case Unfavorable = 'unfavorable';
}
