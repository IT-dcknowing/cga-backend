<?php

namespace App\Domain\Banking\Http\Controllers;

use App\Domain\Banking\Actions\ComputeBankingScore;
use App\Domain\Banking\Actions\CreateFinancingRequest;
use App\Domain\Banking\Actions\ProduceBankingFile;
use App\Domain\Banking\Actions\RecordBankingConsent;
use App\Domain\Banking\Actions\StoreBankingPiece;
use App\Domain\Banking\Actions\WithdrawBankingConsent;
use App\Domain\Banking\Enums\ConsentMethod;
use App\Domain\Banking\Http\Requests\ComputeBankingScoreRequest;
use App\Domain\Banking\Http\Requests\ListFinancingRequestsRequest;
use App\Domain\Banking\Http\Requests\ProduceBankingFileRequest;
use App\Domain\Banking\Http\Requests\RecordWrittenConsentRequest;
use App\Domain\Banking\Http\Requests\ShowBankingDossierRequest;
use App\Domain\Banking\Http\Requests\StoreBankingPieceRequest;
use App\Domain\Banking\Http\Requests\StoreFinancingRequestRequest;
use App\Domain\Banking\Http\Requests\WithdrawConsentRequest;
use App\Domain\Banking\Http\Resources\BankingConsentResource;
use App\Domain\Banking\Http\Resources\BankingDossierResource;
use App\Domain\Banking\Http\Resources\BankingScoreResource;
use App\Domain\Banking\Http\Resources\FinancingRequestResource;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Documents\Http\Resources\DocumentResource;
use App\Domain\Members\Models\Member;
use App\Support\Http\BaseApiController;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * /api/v1/cga/members/{member}/banking : onglet « Bancabilité » du dossier (APPFLOW §4.4, F-BNK-01 à 06) —
 * consentement écrit et retrait, pièces, score avec niveau de conformité et avis bancaire, demandes de financement,
 * dossier PDF. Module activé pour le CGA (middleware « banking », RG-BNK-00).
 */
class BankingDossierController extends BaseApiController
{
    public function show(ShowBankingDossierRequest $request, Member $member): BankingDossierResource|JsonResponse
    {
        return $this->handle(function () use ($member): BankingDossierResource {
            $this->logSubject($member);

            return new BankingDossierResource($member);
        }, action: 'banking.dossier.show');
    }

    public function recordConsent(RecordWrittenConsentRequest $request, Member $member, TenantContext $context, RecordBankingConsent $record): JsonResponse
    {
        return $this->handle(function () use ($request, $member, $context, $record): JsonResponse {
            $consent = $record->execute($member, ConsentMethod::Written, $context->membership(), $request->proof());
            $this->logSubject($consent);

            return (new BankingConsentResource($consent->load(['givenBy', 'recordedBy', 'proofFile'])))->response()->setStatusCode(201);
        }, action: 'banking.consent.record');
    }

    public function withdrawConsent(WithdrawConsentRequest $request, Member $member, TenantContext $context, WithdrawBankingConsent $withdraw): BankingConsentResource|JsonResponse
    {
        return $this->handle(function () use ($member, $context, $withdraw): BankingConsentResource {
            $consent = $withdraw->execute($member, $context->membership());
            $this->logSubject($consent);

            return new BankingConsentResource($consent->load(['givenBy', 'recordedBy', 'proofFile']));
        }, action: 'banking.consent.withdraw');
    }

    public function storePiece(StoreBankingPieceRequest $request, Member $member, BankingPieceType $bankingPieceType, TenantContext $context, StoreBankingPiece $store): JsonResponse
    {
        return $this->handle(function () use ($request, $member, $bankingPieceType, $context, $store): JsonResponse {
            $piece = $store->execute($member, $bankingPieceType, $request->upload(), $request->issuedOn(), $request->fiscalYear(), $context->membership());
            $this->logSubject($piece);

            return (new BankingDossierResource($member->refresh()))->response()->setStatusCode(201);
        }, action: 'banking.pieces.store');
    }

    public function computeScore(ComputeBankingScoreRequest $request, Member $member, ComputeBankingScore $compute): JsonResponse
    {
        return $this->handle(function () use ($request, $member, $compute): JsonResponse {
            $score = $compute->execute($member, $request->complianceLevel(), $request->bankOpinion(), $this->currentUser()->id);
            $this->logSubject($score);

            return (new BankingScoreResource($score))->response()->setStatusCode(201);
        }, action: 'banking.score.compute');
    }

    public function produceFile(ProduceBankingFileRequest $request, Member $member, TenantContext $context, ProduceBankingFile $produce): JsonResponse
    {
        return $this->handle(function () use ($request, $member, $context, $produce): JsonResponse {
            $document = $produce->execute($member, $request->financingRequest(), $context->membership());
            $this->logSubject($document);

            return (new DocumentResource($document))->response()->setStatusCode(202);
        }, action: 'banking.file.produce');
    }

    public function requests(ListFinancingRequestsRequest $request, Member $member): AnonymousResourceCollection|JsonResponse
    {
        return $this->handle(function () use ($member): AnonymousResourceCollection {
            $this->logSubject($member);

            return FinancingRequestResource::collection(
                FinancingRequest::query()->with('bank')->where('member_id', $member->id)->latest('requested_on')->latest('id')->get(),
            );
        }, action: 'banking.requests.index');
    }

    public function storeRequest(StoreFinancingRequestRequest $request, Member $member, TenantContext $context, CreateFinancingRequest $create): JsonResponse
    {
        return $this->handle(function () use ($request, $member, $context, $create): JsonResponse {
            $financing = $create->execute($member, $request->payload($context), $context->membership());
            $this->logSubject($financing);

            return (new FinancingRequestResource($financing))->response()->setStatusCode(201);
        }, action: 'banking.requests.store');
    }
}
