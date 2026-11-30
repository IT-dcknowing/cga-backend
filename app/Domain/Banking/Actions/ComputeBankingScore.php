<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Enums\BankOpinion;
use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Banking\Support\BankingScoreCalculator;
use App\Domain\Members\Models\Member;
use App\Support\Http\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

/**
 * « Recalculer le score » (F-BNK-03, RG-BNK-04) : nouveau score historisé avec le paramétrage du moment, le niveau
 * de conformité déclaré et l'avis bancaire saisis par le CGA. Consentement en cours exigé (RG-BNK-01). Un score
 * n'est jamais modifié : chaque calcul en crée un nouveau.
 */
class ComputeBankingScore
{
    public function __construct(
        private readonly BankingDossier $dossier,
        private readonly BankingScoreCalculator $calculator,
    ) {}

    /**
     * @param  string|null  $actorId  utilisateur qui calcule (celui qui lance un recalcul global)
     *
     * @throws BusinessRuleException banking_consent_required
     */
    public function execute(Member $member, ComplianceLevel $compliance, ?BankOpinion $opinion, ?string $actorId): BankingScore
    {
        return DB::transaction(function () use ($member, $compliance, $opinion, $actorId): BankingScore {
            $member = Member::query()->lockForUpdate()->findOrFail($member->id);
            $this->dossier->ensureConsent($member);
            $result = $this->calculator->compute($member, $compliance, $opinion);

            $score = new BankingScore;
            $score->organization_id = $member->organization_id;
            $score->member_id = $member->id;
            $score->score = $result['score'];
            $score->grade = $result['grade'];
            $score->details = $result['details'];
            $score->bank_opinion = $opinion;
            $score->compliance_level = $compliance;
            $score->computed_by = $actorId;
            $score->computed_at = now()->toImmutable();
            $score->save();

            return $score;
        });
    }
}
