<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Banking\Models\Bank;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Models\Membership;
use App\Support\Http\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * « + Nouvelle demande » (F-BNK-05) : banque du réseau ou partenaire local actif, objet, montant, date ; la demande
 * naît « en préparation ». Consentement en cours exigé (RG-BNK-01).
 */
class CreateFinancingRequest
{
    public function __construct(private readonly BankingDossier $dossier) {}

    /**
     * @param  array{bank: Bank, purpose: string, amount: int, requested_on: CarbonImmutable}  $data
     *
     * @throws BusinessRuleException member_closed, banking_consent_required, banking_bank_inactive
     */
    public function execute(Member $member, array $data, Membership $actor): FinancingRequest
    {
        return DB::transaction(function () use ($member, $data, $actor): FinancingRequest {
            $member = Member::query()->lockForUpdate()->findOrFail($member->id);
            $this->dossier->ensureOpen($member);
            $this->dossier->ensureConsent($member);
            if (! $data['bank']->active) {
                throw new BusinessRuleException('banking_bank_inactive');
            }

            $request = new FinancingRequest;
            $request->organization_id = $member->organization_id;
            $request->member_id = $member->id;
            $request->bank_id = $data['bank']->id;
            $request->purpose = $data['purpose'];
            $request->amount = $data['amount'];
            $request->requested_on = $data['requested_on'];
            $request->status = FinancingStatus::Preparing;
            $request->created_by = $actor->user_id;
            $request->save();

            return $request->load('bank');
        });
    }
}
