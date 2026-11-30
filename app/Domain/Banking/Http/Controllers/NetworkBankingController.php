<?php

namespace App\Domain\Banking\Http\Controllers;

use App\Domain\Banking\Actions\LaunchBankingRecalculation;
use App\Domain\Banking\Actions\SaveBankingPieceType;
use App\Domain\Banking\Http\Requests\NetworkBankingRequest;
use App\Domain\Banking\Http\Requests\SaveBankingPieceTypeRequest;
use App\Domain\Banking\Http\Resources\BankingPieceTypeResource;
use App\Domain\Banking\Models\BankingPieceType;
use App\Support\Http\BaseApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * /api/v1/network/banking : paramétrage de la bancabilité commun au réseau (F-BNK-08, RG-BNK-03 à 05) — liste des
 * pièces du dossier bancaire, « Recalculer tous les scores ». Les critères, poids, seuils, grille et texte du
 * consentement sont des paramètres du registre (GET/PUT/DELETE /network/settings/banking.*).
 */
class NetworkBankingController extends BaseApiController
{
    public function pieceTypes(NetworkBankingRequest $request): AnonymousResourceCollection|JsonResponse
    {
        return $this->handle(fn (): AnonymousResourceCollection => BankingPieceTypeResource::collection(
            BankingPieceType::query()->orderBy('sort_order')->orderBy('label')->get(),
        ), action: 'banking.piece_types.index');
    }

    public function storePieceType(SaveBankingPieceTypeRequest $request, SaveBankingPieceType $save): JsonResponse
    {
        return $this->handle(function () use ($request, $save): JsonResponse {
            $type = $save->execute(null, $request->payload());
            $this->logSubject($type);

            return (new BankingPieceTypeResource($type))->response()->setStatusCode(201);
        }, action: 'banking.piece_types.store');
    }

    public function updatePieceType(SaveBankingPieceTypeRequest $request, BankingPieceType $bankingPieceType, SaveBankingPieceType $save): BankingPieceTypeResource|JsonResponse
    {
        return $this->handle(function () use ($request, $bankingPieceType, $save): BankingPieceTypeResource {
            $type = $save->execute($bankingPieceType, $request->payload());
            $this->logSubject($type);

            return new BankingPieceTypeResource($type);
        }, action: 'banking.piece_types.update');
    }

    public function recalculate(NetworkBankingRequest $request, LaunchBankingRecalculation $launch): JsonResponse
    {
        return $this->handle(fn (): JsonResponse => response()->json(['data' => ['queued' => $launch->execute($this->currentUser())]], 202), action: 'banking.scores.recalculate');
    }
}
