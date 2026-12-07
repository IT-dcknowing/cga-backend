<?php

namespace App\Domain\Members\Enums;

/**
 * Application Flow de DC-KNOWING dont un agent demande un lien d'accès (décision 0025) : l'adresse de son
 * service est dans `integrations.flow.base_urls.<valeur>`.
 */
enum FlowApp: string
{
    case RhFlow = 'rhflow';
    case SellFlow = 'sellflow';
    case ComptaFlow = 'comptaflow';
}
