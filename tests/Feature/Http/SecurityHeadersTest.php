<?php

/*
 * En-têtes de sécurité posés par l'application (02-TRD §6.7, A02 ; config/security.php) : sur chaque réponse,
 * erreurs comprises, quel que soit le serveur web ; HSTS sur HTTPS seulement.
 */

it('02-TRD §6.7 A02 : pose nosniff, refus des cadres, référent, permissions et une CSP qui n\'autorise rien', function () {
    $this->getJson('/api/health')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'")
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('n\'annonce jamais la version de PHP (X-Powered-By)', function () {
    $this->getJson('/api/health')->assertHeaderMissing('X-Powered-By');
});

it('pose aussi les en-têtes sur une erreur (401, 404)', function () {
    $this->getJson('/api/v1/me')->assertUnauthorized()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->getJson('/api/v1/route-inconnue')->assertNotFound()->assertHeader('Content-Security-Policy');
});

it('envoie HSTS sur HTTPS, avec la durée paramétrée', function () {
    config(['security.headers.hsts_max_age' => 600]);

    $this->getJson('https://localhost/api/health')->assertHeader('Strict-Transport-Security', 'max-age=600; includeSubDomains');
});

it('laisse la documentation locale de l\'API sans la CSP de l\'API', function () {
    expect(request()->create('/docs/api')->is(...config('security.headers.csp_excluded_paths')))->toBeTrue();
});
