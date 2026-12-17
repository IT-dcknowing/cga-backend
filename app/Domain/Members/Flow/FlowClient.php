<?php

namespace App\Domain\Members\Flow;

use App\Domain\Members\Enums\FlowApp;
use App\Support\Http\Exceptions\ExternalServiceException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Services des applications Flow de DC-KNOWING — RH Flow, Sell Flow, Compta Flow (décision 0025) : lien d'accès
 * au dossier d'un adhérent, demandé par son identifiant dans l'application sur
 * `GET {integrations.flow.base_urls.<app>}/cga_connect/link/{id}`, sans authentification ; le service renvoie le
 * lien en texte brut. En cas d'erreur, le client écrit au journal applicatif (`Log::info`) l'adresse appelée et le
 * statut et la réponse du service, ou l'erreur de connexion ; `MemberAccessController::flowLink` y écrit le lien
 * rendu (décision 0025).
 * Seul un lien web (http ou https) est rendu, pour qu'aucun `javascript:` ne parvienne au navigateur (OWASP A03).
 */
class FlowClient
{
    /** Longueur maximale d'un lien accepté (caractères). */
    private const MAX_LINK_LENGTH = 2048;

    /** Longueur maximale de la réponse du service écrite au journal en cas d'erreur (caractères). */
    private const LOGGED_BODY_LENGTH = 500;

    public function __construct(
        private readonly Http $http,
        private readonly Repository $config,
    ) {}

    /**
     * @throws ExternalServiceException adresse du service non réglée, service injoignable ou réponse inattendue
     */
    public function link(FlowApp $app, string $id): string
    {
        $url = $this->baseUrl($app).'/cga_connect/link/'.rawurlencode($id);

        try {
            $response = $this->http->accept('text/plain')
                ->timeout($this->config->integer('integrations.flow.timeout_seconds'))
                ->get($url);
        } catch (ConnectionException $exception) {
            Log::info('Service Flow injoignable', ['app' => $app->value, 'url' => $url, 'error' => $exception->getMessage()]);

            throw new ExternalServiceException($app->value, 'Service '.$app->value.' injoignable.', $exception);
        } catch (Throwable $exception) {
            Log::info('Erreur d\'appel du service Flow', ['app' => $app->value, 'url' => $url, 'error' => $exception->getMessage()]);

            throw new ExternalServiceException($app->value, 'Erreur d\'appel du service '.$app->value.'.', $exception);
        }

        $link = trim($response->body());
        if (! $response->successful() || ! $this->isWebLink($link)) {
            Log::info('Réponse inattendue du service Flow', [
                'app' => $app->value,
                'url' => $url,
                'status' => $response->status(),
                'body' => Str::limit($link, self::LOGGED_BODY_LENGTH),
            ]);

            throw new ExternalServiceException($app->value, 'Réponse inattendue du service '.$app->value.' (HTTP '.$response->status().').');
        }

        return $link;
    }

    /**
     * @throws ExternalServiceException adresse absente ou qui n'est pas une adresse web
     */
    private function baseUrl(FlowApp $app): string
    {
        $baseUrl = rtrim(trim((string) $this->config->get('integrations.flow.base_urls.'.$app->value)), '/');
        if (! $this->isWebLink($baseUrl)) {
            Log::info('Adresse du service Flow non réglée', ['app' => $app->value, 'base_url' => $baseUrl]);

            throw new ExternalServiceException($app->value, 'Adresse du service '.$app->value.' non réglée ('.strtoupper($app->value).'_BAKEND_URL).');
        }

        return $baseUrl;
    }

    private function isWebLink(string $url): bool
    {
        return $url !== ''
            && strlen($url) <= self::MAX_LINK_LENGTH
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
