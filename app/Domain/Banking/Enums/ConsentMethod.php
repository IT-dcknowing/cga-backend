<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * Mode de recueil du consentement bancaire (RG-BNK-01) : en ligne par l'accès principal de l'adhérent, ou
 * par écrit (accord signé déposé par le CGA).
 */
enum ConsentMethod: string
{
    use HasLabel;

    case Online = 'online';
    case Written = 'written';
}
