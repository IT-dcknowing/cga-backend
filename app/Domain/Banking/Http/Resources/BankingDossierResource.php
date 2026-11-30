<?php

namespace App\Domain\Banking\Http\Resources;

use App\Domain\Banking\Data\PieceState;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Members\Enums\MemberStatus;
use App\Domain\Members\Models\Member;
use App\Support\Config\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Dossier bancaire d'un adhérent (APPFLOW §4.4 et §5, F-BNK-01 à 07) : consentement (en cours, retiré : dossier
 * gelé), texte présenté avant l'accord, état du dossier et des pièces, dernier score et historique, demandes de
 * financement, actions permises. Sans consentement jamais donné, rien n'est constitué : seul le consentement est
 * rendu. Vue de l'adhérent (« Ma bancabilité ») : sans les fichiers, et rien d'autre que le texte sans accord en
 * cours.
 *
 * @property Member $resource
 */
class BankingDossierResource extends JsonResource
{
    private const HISTORY = 10;

    public function __construct(Member $member, private readonly bool $memberView = false, private readonly bool $canConsent = false)
    {
        parent::__construct($member);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $member = $this->resource;
        $dossier = app(BankingDossier::class);
        $consent = BankingConsent::query()->with(['givenBy', 'recordedBy', 'proofFile'])->where('member_id', $member->id)->latest('given_at')->first();
        $active = $consent?->isActive() === true;
        $readable = $this->memberView ? $active : $consent !== null;
        $open = ! in_array($member->status, [MemberStatus::Radiated, MemberStatus::Closed], true);
        $pieces = $readable ? $dossier->pieces($member) : [];
        $score = $readable ? $dossier->latestScore($member) : null;

        return [
            'member' => ['id' => $member->id, 'company_name' => $member->company_name, 'ncc' => $member->ncc],
            'consent' => $consent === null || ($this->memberView && ! $active) ? null : (new BankingConsentResource($consent))->toArray($request),
            'consent_active' => $active,
            'frozen' => $consent !== null && ! $active,
            'consent_text' => (string) app(SettingsService::class)->get('banking.consent_text'),
            'dossier_status' => $readable ? $dossier->status($pieces)->value : null,
            'dossier_status_label' => $readable ? $dossier->status($pieces)->label() : null,
            'pieces' => array_map(fn (PieceState $state): array => (new PieceStateResource($state, ! $this->memberView))->toArray($request), $pieces),
            'score' => $score === null ? null : (new BankingScoreResource($score))->toArray($request),
            'scores' => ! $readable ? [] : BankingScore::query()->where('member_id', $member->id)->latest('computed_at')->latest('id')->limit(self::HISTORY)->get()
                ->map(static fn (BankingScore $row): array => ['id' => $row->id, 'score' => $row->score, 'grade' => $row->grade->value, 'computed_at' => $row->computed_at->toIso8601ZuluString()])
                ->all(),
            'requests' => ! $readable ? [] : FinancingRequest::query()->with('bank')->where('member_id', $member->id)->latest('requested_on')->latest('id')->get()
                ->map(static fn (FinancingRequest $financing): array => (new FinancingRequestResource($financing))->toArray($request))
                ->all(),
            'can' => $this->memberView
                ? ['give_consent' => $this->canConsent && ! $active && $open, 'withdraw_consent' => $this->canConsent && $active]
                : [
                    'record_consent' => ! $active && $open,
                    'withdraw_consent' => $active,
                    'upload' => $active && $open,
                    'compute' => $active,
                    'produce_file' => $active && $open && $score !== null,
                    'create_request' => $active && $open,
                ],
        ];
    }
}
