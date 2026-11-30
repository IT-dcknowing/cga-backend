<?php

namespace App\Domain\Banking\Http\Resources;

use App\Domain\Banking\Models\BankingConsent;
use App\Support\Files\StorageService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Consentement au dossier bancaire (RG-BNK-01) : mode (en ligne, écrit), date, auteur, accord signé (lien signé),
 * texte accepté, retrait.
 *
 * @property BankingConsent $resource
 */
class BankingConsentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $consent = $this->resource;

        return [
            'id' => $consent->id,
            'method' => $consent->method->value,
            'method_label' => $consent->method->label(),
            'active' => $consent->isActive(),
            'given_at' => $consent->given_at->toIso8601ZuluString(),
            'given_by' => $consent->givenBy?->fullName(),
            'recorded_by' => $consent->recordedBy->fullName(),
            'consent_text' => $consent->consent_text,
            'proof' => $consent->proofFile === null ? null : [
                'id' => $consent->proofFile->id,
                'name' => $consent->proofFile->original_name,
                'url' => app(StorageService::class)->temporaryUrl($consent->proofFile),
            ],
            'withdrawn_at' => $consent->withdrawn_at?->toIso8601ZuluString(),
        ];
    }
}
