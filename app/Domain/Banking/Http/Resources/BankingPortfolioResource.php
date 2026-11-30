<?php

namespace App\Domain\Banking\Http\Resources;

use App\Domain\Banking\Enums\DossierStatus;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Members\Models\Member;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ligne du portefeuille bancaire (APPFLOW §4.4) : adhérent, consentement en cours ou retiré, dernier score et note,
 * pièces obligatoires disponibles, état du dossier, demandes en cours (en préparation ou déposées).
 *
 * @property Member $resource
 */
class BankingPortfolioResource extends JsonResource
{
    /**
     * @param  array{status: DossierStatus, available: int, required: int}  $summary
     */
    public function __construct(
        Member $member,
        private readonly ?BankingScore $score,
        private readonly array $summary,
        private readonly bool $consentActive,
        private readonly int $openRequests,
    ) {
        parent::__construct($member);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $member = $this->resource;

        return [
            'member' => ['id' => $member->id, 'company_name' => $member->company_name, 'ncc' => $member->ncc],
            'consent_active' => $this->consentActive,
            'score' => $this->score?->score,
            'grade' => $this->score?->grade->value,
            'computed_at' => $this->score?->computed_at->toIso8601ZuluString(),
            'pieces' => ['available' => $this->summary['available'], 'required' => $this->summary['required']],
            'dossier_status' => $this->summary['status']->value,
            'dossier_status_label' => $this->summary['status']->label(),
            'open_requests' => $this->openRequests,
        ];
    }
}
