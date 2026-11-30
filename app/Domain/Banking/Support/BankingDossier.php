<?php

namespace App\Domain\Banking\Support;

use App\Domain\Banking\Data\PieceState;
use App\Domain\Banking\Enums\BankingPieceStatus;
use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Enums\DossierStatus;
use App\Domain\Banking\Enums\PieceSource;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingPiece;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Documents\Enums\DocumentStatus;
use App\Domain\Documents\Enums\DocumentType;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Members\Enums\MemberStatus;
use App\Domain\Members\Models\Member;
use App\Support\Http\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Dossier bancaire d'un adhérent (PRD M18, décision 0022) :
 * - consentement en cours exigé pour toute constitution du dossier (RG-BNK-01) ; après un retrait, le dossier est
 *   gelé : plus de pièce, de score, de demande ni de PDF, l'existant reste lisible par le CGA ;
 * - état des pièces paramétrées par le CNCGA (RG-BNK-02, 03) : une pièce déposée expire à sa date (délivrance +
 *   validité en mois) ou à son millésime (états financiers N-1, N-2 de l'année en cours) ; l'attestation d'adhésion
 *   vient des documents émis, la fiche de conformité du niveau déclaré par le CGA ;
 * - état du dossier : incomplet si une pièce obligatoire manque, « pièces expirées » si une pièce obligatoire a
 *   expiré, complet sinon.
 */
class BankingDossier
{
    public function activeConsent(Member $member): ?BankingConsent
    {
        return BankingConsent::query()->where('member_id', $member->id)->whereNull('withdrawn_at')->latest('given_at')->first();
    }

    /**
     * @throws BusinessRuleException banking_consent_required (dossier sans consentement en cours, ou gelé)
     */
    public function ensureConsent(Member $member): BankingConsent
    {
        return $this->activeConsent($member) ?? throw new BusinessRuleException('banking_consent_required');
    }

    /**
     * @throws BusinessRuleException member_closed
     */
    public function ensureOpen(Member $member): void
    {
        if (in_array($member->status, [MemberStatus::Radiated, MemberStatus::Closed], true)) {
            throw new BusinessRuleException('member_closed');
        }
    }

    public function latestScore(Member $member): ?BankingScore
    {
        return BankingScore::query()->where('member_id', $member->id)->latest('computed_at')->latest('id')->first();
    }

    /**
     * Pièces actives du paramétrage, dans leur ordre, avec leur état à la date donnée.
     *
     * @param  ComplianceLevel|null  $declared  niveau de conformité qui vient d'être déclaré (calcul d'un score)
     * @return list<PieceState>
     */
    public function pieces(Member $member, ?ComplianceLevel $declared = null, ?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::parse($today ?? today())->startOfDay();
        $uploaded = BankingPiece::query()->with('file')->where('member_id', $member->id)->get()->keyBy('piece_type_id');
        $certificate = $this->certificates([$member->id])->get($member->id);
        $declaredOn = $declared !== null ? $today : $this->latestScore($member)?->computed_at;

        return $this->states($this->types(), $uploaded, $certificate, $declaredOn, $today);
    }

    /**
     * Résumé des dossiers d'une page du portefeuille, en quelques requêtes : état du dossier et pièces obligatoires
     * disponibles.
     *
     * @param  Collection<int, Member>  $members
     * @return array<string, array{status: DossierStatus, available: int, required: int}>
     */
    public function summaries(Collection $members, ?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::parse($today ?? today())->startOfDay();
        $ids = $members->pluck('id')->all();
        $types = $this->types();
        $uploaded = BankingPiece::query()->whereIn('member_id', $ids)->get()->groupBy('member_id');
        $certificates = $this->certificates($ids);
        $declared = BankingScore::query()->whereIn('member_id', $ids)->orderBy('computed_at')->get(['member_id', 'computed_at'])->pluck('computed_at', 'member_id');

        $summaries = [];
        foreach ($ids as $id) {
            $states = $this->states(
                $types,
                ($uploaded->get($id) ?? collect())->keyBy('piece_type_id'),
                $certificates->get($id),
                $declared->get($id),
                $today,
            );
            $mandatory = array_filter($states, static fn (PieceState $state): bool => $state->type->mandatory);
            $summaries[$id] = [
                'status' => $this->status($states),
                'available' => count(array_filter($mandatory, static fn (PieceState $state): bool => $state->available())),
                'required' => count($mandatory),
            ];
        }

        return $summaries;
    }

    /**
     * @param  list<PieceState>  $pieces
     */
    public function status(array $pieces): DossierStatus
    {
        $mandatory = array_filter($pieces, static fn (PieceState $state): bool => $state->type->mandatory);
        foreach ($mandatory as $state) {
            if ($state->status === BankingPieceStatus::Missing) {
                return DossierStatus::Incomplete;
            }
        }
        foreach ($mandatory as $state) {
            if ($state->status === BankingPieceStatus::Expired) {
                return DossierStatus::Expired;
            }
        }

        return DossierStatus::Complete;
    }

    /**
     * Expiration d'une pièce déposée (RG-BNK-02) : date de délivrance + validité en mois.
     */
    public function expiresAt(BankingPieceType $type, ?CarbonInterface $issuedOn): ?CarbonImmutable
    {
        if ($type->validity_months === null || $issuedOn === null) {
            return null;
        }

        return CarbonImmutable::parse($issuedOn)->addMonthsNoOverflow($type->validity_months);
    }

    public function pieceStatus(BankingPieceType $type, ?CarbonInterface $expiresAt, ?int $fiscalYear, ?CarbonInterface $today = null): BankingPieceStatus
    {
        $today = CarbonImmutable::parse($today ?? today())->startOfDay();
        if ($expiresAt !== null && CarbonImmutable::parse($expiresAt)->lt($today)) {
            return BankingPieceStatus::Expired;
        }
        if ($type->vintage_offset !== null && ($fiscalYear === null || $fiscalYear < $today->year - $type->vintage_offset)) {
            return BankingPieceStatus::Expired;
        }

        return BankingPieceStatus::Available;
    }

    /**
     * @return Collection<int, BankingPieceType>
     */
    private function types(): Collection
    {
        return BankingPieceType::query()->where('active', true)->orderBy('sort_order')->orderBy('label')->get();
    }

    /**
     * Dernière attestation d'adhésion valide de chaque dossier.
     *
     * @param  list<string>  $memberIds
     * @return Collection<string, GeneratedDocument>
     */
    private function certificates(array $memberIds): Collection
    {
        return GeneratedDocument::query()
            ->whereIn('member_id', $memberIds)
            ->where('type', DocumentType::MembershipCertificate)
            ->where('status', DocumentStatus::Valid)
            ->orderBy('issued_at')
            ->get()
            ->keyBy('member_id');
    }

    /**
     * @param  Collection<int, BankingPieceType>  $types
     * @param  Collection<array-key, BankingPiece>  $uploaded  pièces déposées du dossier, par type
     * @param  CarbonInterface|null  $declaredOn  date de la dernière déclaration du niveau de conformité
     * @return list<PieceState>
     */
    private function states(Collection $types, Collection $uploaded, ?GeneratedDocument $certificate, ?CarbonInterface $declaredOn, CarbonImmutable $today): array
    {
        $states = [];
        foreach ($types as $type) {
            $states[] = match ($type->automatic_source) {
                'membership_certificate' => $this->certificate($type, $certificate, $today),
                'compliance' => $declaredOn === null
                    ? new PieceState($type, PieceSource::Automatic, BankingPieceStatus::Missing)
                    : new PieceState($type, PieceSource::Automatic, BankingPieceStatus::Available, issuedOn: $declaredOn),
                default => $this->uploaded($type, $uploaded->get($type->id), $today),
            };
        }

        return $states;
    }

    private function uploaded(BankingPieceType $type, ?BankingPiece $piece, CarbonImmutable $today): PieceState
    {
        if ($piece === null) {
            return new PieceState($type, PieceSource::Upload, BankingPieceStatus::Missing);
        }

        return new PieceState(
            $type,
            PieceSource::Upload,
            $this->pieceStatus($type, $piece->expires_at, $piece->fiscal_year, $today),
            $piece,
            $piece->relationLoaded('file') ? $piece->file : null,
            $piece->issued_on,
            $piece->fiscal_year,
            $piece->expires_at,
        );
    }

    /**
     * Attestation d'adhésion de l'exercice : expirée après sa date de validité, ou après son exercice sans date.
     */
    private function certificate(BankingPieceType $type, ?GeneratedDocument $certificate, CarbonImmutable $today): PieceState
    {
        if ($certificate === null) {
            return new PieceState($type, PieceSource::Automatic, BankingPieceStatus::Missing);
        }
        $expired = $certificate->valid_until !== null
            ? CarbonImmutable::parse($certificate->valid_until)->lt($today)
            : $certificate->fiscal_year !== null && $certificate->fiscal_year < $today->year;

        return new PieceState(
            $type,
            PieceSource::Automatic,
            $expired ? BankingPieceStatus::Expired : BankingPieceStatus::Available,
            issuedOn: $certificate->issued_at,
            fiscalYear: $certificate->fiscal_year,
            expiresAt: $certificate->valid_until,
        );
    }
}
