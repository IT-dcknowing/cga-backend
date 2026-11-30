<?php

namespace App\Support\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * En-têtes de sécurité de chaque réponse (02-TRD §6.7, A02 ; config/security.php) : nosniff, refus d'affichage
 * dans un cadre, politique de référent et de permissions, CSP, et HSTS sur HTTPS. Un en-tête déjà posé (par une
 * réponse particulière) est gardé.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);
        $config = (array) config('security.headers');

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => (string) $config['referrer_policy'],
            'Permissions-Policy' => (string) $config['permissions_policy'],
        ];
        if (! $request->is(...(array) $config['csp_excluded_paths'])) {
            $headers['Content-Security-Policy'] = (string) $config['content_security_policy'];
        }
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age='.(int) $config['hsts_max_age'].'; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        // La version de PHP n'est jamais annoncée (scan ZAP du lot 9 ; expose_php=Off reste conseillé au serveur).
        $response->headers->remove('X-Powered-By');
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
