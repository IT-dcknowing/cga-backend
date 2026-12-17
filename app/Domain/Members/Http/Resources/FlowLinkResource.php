<?php

namespace App\Domain\Members\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lien d'accès au dossier d'un adhérent dans une application Flow (décision 0025) : l'application et le lien
 * qu'elle a renvoyé, que le SPA ouvre dans le même onglet.
 *
 * @property array{app: string, link: string} $resource
 */
class FlowLinkResource extends JsonResource
{
    public function __construct(string $app, string $link)
    {
        parent::__construct(['app' => $app, 'link' => $link]);
    }

    /**
     * @return array{app: string, link: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'app' => $this->resource['app'],
            'link' => $this->resource['link'],
        ];
    }
}
