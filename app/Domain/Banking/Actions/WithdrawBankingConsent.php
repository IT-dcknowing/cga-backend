<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Models\Membership;
use App\Support\Http\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

/**
 * Retrait du consentement (RG-BNK-01, décision 0022) : par l'adhérent depuis « Ma bancabilité », ou par le CGA qui
 * reçoit le retrait par écrit. Le dossier est gelé : plus de pièce, de score, de demande ni de PDF tant qu'un
 * nouveau consentement n'est pas donné ; rien n'est effacé et l'existant reste lisible par le CGA.
 */
class WithdrawBankingConsent
{
    /**
     * @throws BusinessRuleException banking_consent_missing
     */
    public function execute(Member $member, Membership $actor): BankingConsent
    {
        return DB::transaction(function () use ($member, $actor): BankingConsent {
            $consent = BankingConsent::query()->where('member_id', $member->id)->whereNull('withdrawn_at')->lockForUpdate()->first()
                ?? throw new BusinessRuleException('banking_consent_missing');
            $consent->withdrawn_at = now()->toImmutable();
            $consent->withdrawn_by_user_id = $actor->user_id;
            $consent->save();

            return $consent;
        });
    }
}
