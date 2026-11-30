<?php

namespace App\Domain\Banking\Http\Controllers;

use App\Domain\Banking\Actions\RecordBankingConsent;
use App\Domain\Banking\Actions\WithdrawBankingConsent;
use App\Domain\Banking\Enums\ConsentMethod;
use App\Domain\Banking\Http\Requests\OwnConsentRequest;
use App\Domain\Banking\Http\Requests\ShowOwnBankingRequest;
use App\Domain\Banking\Http\Resources\BankingDossierResource;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Members\Models\Member;
use App\Support\Http\BaseApiController;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * /api/v1/member/banking : « Ma bancabilité » (F-BNK-07, APPFLOW §5) — score, pièces, demandes ; sans accord en
 * cours, le texte du consentement et « Donner mon accord » (accès principal seulement), puis le retrait.
 */
class MemberBankingController extends BaseApiController
{
    public function show(ShowOwnBankingRequest $request, TenantContext $context): BankingDossierResource|JsonResponse
    {
        return $this->handle(function () use ($context): BankingDossierResource {
            $member = $this->ownMember($context);
            $this->logSubject($member);

            return new BankingDossierResource($member, true, Gate::allows('consentOwn', BankingConsent::class));
        }, action: 'member.banking.show');
    }

    public function consent(OwnConsentRequest $request, TenantContext $context, RecordBankingConsent $record): JsonResponse
    {
        return $this->handle(function () use ($context, $record): JsonResponse {
            $member = $this->ownMember($context);
            $consent = $record->execute($member, ConsentMethod::Online, $context->membership());
            $this->logSubject($consent);

            return (new BankingDossierResource($member, true, true))->response()->setStatusCode(201);
        }, action: 'member.banking.consent');
    }

    public function withdraw(OwnConsentRequest $request, TenantContext $context, WithdrawBankingConsent $withdraw): BankingDossierResource|JsonResponse
    {
        return $this->handle(function () use ($context, $withdraw): BankingDossierResource {
            $member = $this->ownMember($context);
            $consent = $withdraw->execute($member, $context->membership());
            $this->logSubject($consent);

            return new BankingDossierResource($member, true, true);
        }, action: 'member.banking.withdraw');
    }

    private function ownMember(TenantContext $context): Member
    {
        return Member::query()->findOrFail($context->memberId());
    }
}
