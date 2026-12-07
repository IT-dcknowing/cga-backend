<?php

namespace App\Domain\Members\Flow;

use App\Domain\Members\Enums\FlowApp;
use App\Support\Http\Exceptions\ExternalServiceException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Throwable;

/**
 * Services des applications Flow de DC-KNOWING — RH Flow, Sell Flow, Compta Flow (décision 0025) : lien d'accès
 * au dossier d'un adhérent, demandé par son identifiant dans l'application sur
 * `GET {integrations.flow.base_urls.<app>}/cga_connect/link/{id}`, sans authentification ; le service renvoie le
 * lien en texte brut. Le lien peut porter un jeton d'accès : il ne va jamais au journal, pas plus que la réponse
 * du service (02-TRD §6.5). Seul un lien web (http ou https) est rendu, pour qu'aucun `javascript:` ne parvienne
 * au navigateur (OWASP A03).
 */
class FlowClient
{
    /** Longueur maximale d'un lien accepté (caractères). */
    private const MAX_LINK_LENGTH = 2048;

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
            throw new ExternalServiceException($app->value, 'Service '.$app->value.' injoignable.', $exception);
        } catch (Throwable $exception) {
            throw new ExternalServiceException($app->value, 'Erreur d\'appel du service '.$app->value.'.', $exception);
        }

        $link = trim($response->body());
        if (! $response->successful() || ! $this->isWebLink($link)) {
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
