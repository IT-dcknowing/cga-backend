<?php

namespace App\Domain\Banking\Enums;

use App\Support\Enums\HasLabel;

/**
 * Statut d'une demande de financement (F-BNK-05) : en préparation, déposée, accordée, rejetée.
 */
enum FinancingStatus: string
{
    use HasLabel;

    case Preparing = 'preparing';
    case Submitted = 'submitted';
    case Granted = 'granted';
    case Rejected = 'rejected';
}
