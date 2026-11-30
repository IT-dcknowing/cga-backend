<?php

/*
 * En-têtes de sécurité posés par l'application sur chaque réponse (02-TRD §6.7, A02), en plus de ceux du
 * serveur web (infra/) : ils restent garantis quel que soit l'hébergement (Nginx, Apache cPanel, serveur de
 * développement). L'API ne renvoie que du JSON et des fichiers : sa politique CSP n'autorise aucune ressource.
 */
return [
    'headers' => [
        // Durée de HSTS en secondes ; l'en-tête n'est envoyé que sur une requête HTTPS.
        'hsts_max_age' => (int) env('HSTS_MAX_AGE_SECONDS', 31536000),
        'content_security_policy' => (string) env('API_CSP_POLICY', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'"),
        'referrer_policy' => (string) env('REFERRER_POLICY', 'strict-origin-when-cross-origin'),
        'permissions_policy' => (string) env('PERMISSIONS_POLICY', 'camera=(), microphone=(), geolocation=()'),
        // Pages de la documentation de l'API (Scramble, poste local seulement) : leur interface charge des
        // scripts ; la CSP de l'API ne s'y applique pas.
        'csp_excluded_paths' => ['docs/api', 'docs/api/*'],
    ],
];
