<?php

namespace App\Domain\Banking\Composers;

use App\Domain\Banking\Data\PieceState;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Documents\Composers\CgaIdentity;
use App\Domain\Documents\Composers\DocumentComposer;
use App\Domain\Documents\Data\DocumentContent;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Documents\Support\DocumentFormat;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * Dossier bancaire PDF (F-BNK-06, modèle banking_file) : identité du centre et de l'adhérent, score et note du
 * dernier calcul fait avant l'émission (critères, poids, points), niveau de conformité déclaré, avis bancaire, état
 * des pièces à la date d'émission et, pour une demande de financement, banque, objet, montant et date. Jamais le
 * portefeuille ni l'apporteur. Cachet de vérification : QR code de la chaîne documentaire.
 */
class BankingFileComposer implements DocumentComposer
{
    public function __construct(
        private readonly CgaIdentity $identity,
        private readonly BankingDossier $dossier,
    ) {}

    public function compose(GeneratedDocument $document): DocumentContent
    {
        $issuer = Organization::query()->with(['logo', 'signature', 'stamp'])->findOrFail($document->organization_id);
        $member = Member::query()->with('commune')->findOrFail($document->member_id);
        $issuedAt = CarbonImmutable::parse($document->issued_at ?? now());
        $request = $document->source_type === 'financing_request'
            ? FinancingRequest::query()->with('bank')->find($document->source_id)
            : null;
        $score = $document->source_type === 'banking_score'
            ? BankingScore::query()->findOrFail($document->source_id)
            : BankingScore::query()->where('member_id', $member->id)->where('computed_at', '<=', $issuedAt)->latest('computed_at')->latest('id')->firstOrFail();
        $pieces = $this->dossier->pieces($member, null, $issuedAt);

        return new DocumentContent([
            ...$this->identity->values($issuer),
            'member_name' => $member->company_name,
            'member_legal_form' => $member->legal_form->label(),
            'member_ncc' => $member->ncc,
            'member_rccm' => DocumentFormat::text($member->rccm),
            'member_tax_regime' => $member->regime->label(),
            'member_activities' => DocumentFormat::text($member->main_activity),
            'member_address' => DocumentFormat::text(implode(', ', array_filter([$member->address, $member->commune?->name]))),
            'score_value' => (string) __('banking.score_value', ['score' => $score->score]),
            'score_grade' => $score->grade->label(),
            'score_date' => DocumentFormat::date($score->computed_at),
            'compliance_level' => $score->compliance_level->label(),
            'bank_opinion' => $score->bank_opinion?->label() ?? (string) __('banking.no_opinion'),
            'dossier_status' => $this->dossier->status($pieces)->label(),
            'request_bank' => DocumentFormat::text($request?->bank->name),
            'request_purpose' => DocumentFormat::text($request?->purpose),
            'request_amount' => DocumentFormat::amount($request?->amount),
            'request_date' => DocumentFormat::date($request?->requested_on),
            'document_date' => DocumentFormat::date($document->issued_at),
        ], $this->identity->images($issuer), [
            'criterion_label' => $this->criteria($score),
            'piece_label' => $pieces === []
                ? [array_fill_keys(['piece_label', 'piece_status', 'piece_date'], DocumentFormat::text(null))]
                : array_map(fn (PieceState $state): array => [
                    'piece_label' => $state->type->label,
                    'piece_status' => $state->status->label(),
                    'piece_date' => $this->pieceDate($state),
                ], $pieces),
        ]);
    }

    /**
     * @return list<array<string, string>>
     */
    private function criteria(BankingScore $score): array
    {
        $rows = [];
        foreach ((array) ($score->details['criteria'] ?? []) as $key => $criterion) {
            $rows[] = [
                'criterion_label' => (string) __("banking.criteria.{$key}"),
                'criterion_weight' => DocumentFormat::rate((int) ($criterion['weight'] ?? 0)),
                'criterion_score' => (string) __('banking.score_value', ['score' => $this->number((float) ($criterion['score'] ?? 0))]),
                'criterion_points' => $this->number((float) ($criterion['points'] ?? 0)),
            ];
        }

        // Un tableau sans ligne perdrait son en-tête de sens : une ligne vide le garde lisible.
        return $rows !== [] ? $rows : [array_fill_keys(['criterion_label', 'criterion_weight', 'criterion_score', 'criterion_points'], DocumentFormat::text(null))];
    }

    private function pieceDate(PieceState $state): string
    {
        if ($state->fiscalYear !== null && $state->type->vintage_offset !== null) {
            return (string) __('banking.piece_fiscal_year', ['year' => $state->fiscalYear]);
        }
        if ($state->expiresAt !== null) {
            return (string) __('banking.piece_expires', ['date' => DocumentFormat::shortDate($state->expiresAt)]);
        }

        return $state->issuedOn === null ? DocumentFormat::text(null) : DocumentFormat::shortDate($state->issuedOn);
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ' '), '0'), ',');
    }
}
