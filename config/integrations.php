<?php

use App\Domain\Payments\Fne\DgiApiFneCertifier;

return [

    /*
    |--------------------------------------------------------------------------
    | Intégrations externes (02-TRD §10 bis)
    |--------------------------------------------------------------------------
    |
    | Pilote de chaque mode, hôtes autorisés (liste blanche contre la
    | falsification de requêtes, OWASP A10) et délai maximal des appels. Les
    | identifiants restent par organisation, chiffrés en base, jamais ici.
    |
    */

    // Certification FNE (RG-FNE-03) : le mode manuel n'appelle aucun service ; Sell Flow attend son API.
    'fne' => [
        'drivers' => [
            'dgi_api' => DgiApiFneCertifier::class,
        ],
        'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('FNE_ALLOWED_HOSTS', ''))))),
        'timeout_seconds' => (int) env('FNE_HTTP_TIMEOUT', 30),
    ],

    // Applications Flow (décision 0025) : lien d'accès au dossier d'un adhérent, demandé par son identifiant dans
    // l'application (`GET {base_url}/cga_connect/link/{id}`, sans authentification, lien renvoyé en texte brut).
    'flow' => [
        'base_urls' => [
            'rhflow' => env('RHFLOW_BAKEND_URL'),
            'sellflow' => env('SELLFLOW_BAKEND_URL'),
            'comptaflow' => env('COMPTAFLOW_BAKEND_URL'),
        ],
        'timeout_seconds' => (int) env('FLOW_HTTP_TIMEOUT', 10),
    ],

];
