<?php

namespace App\Domain\Banking\Http\Controllers;

use App\Domain\Banking\Actions\SaveBank;
use App\Domain\Banking\Http\Requests\ListBanksRequest;
use App\Domain\Banking\Http\Requests\SaveBankRequest;
use App\Domain\Banking\Http\Resources\BankResource;
use App\Domain\Banking\Models\Bank;
use App\Support\Http\BaseApiController;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Banques partenaires (F-BNK-04) : /api/v1/cga/banking/banks (banques du réseau en lecture, partenaires locaux
 * éditables, module activé) et /api/v1/network/banking/banks (banques sous convention réseau, CNCGA).
 */
class BankController extends BaseApiController
{
    public function index(ListBanksRequest $request, TenantContext $context): AnonymousResourceCollection|JsonResponse
    {
        return $this->handle(function () use ($request, $context): AnonymousResourceCollection {
            $banks = $request->routeIs('network.*')
                ? Bank::query()->whereNull('organization_id')
                : Bank::query()->visibleTo($context->organizationId());

            return BankResource::collection($banks->orderByRaw('organization_id IS NOT NULL')->orderBy('name')->get());
        }, action: $request->routeIs('network.*') ? 'banking.network_banks.index' : 'banking.banks.index');
    }

    public function store(SaveBankRequest $request, TenantContext $context, SaveBank $save): JsonResponse
    {
        $network = $request->routeIs('network.*');

        return $this->handle(function () use ($request, $context, $save, $network): JsonResponse {
            $bank = $save->execute(null, $request->payload(), $network ? null : $context->organizationId());
            $this->logSubject($bank);

            return (new BankResource($bank))->response()->setStatusCode(201);
        }, action: $network ? 'banking.network_banks.store' : 'banking.banks.store');
    }

    public function update(SaveBankRequest $request, Bank $bank, SaveBank $save): BankResource|JsonResponse
    {
        $network = $request->routeIs('network.*');

        return $this->handle(function () use ($request, $bank, $save): BankResource {
            $updated = $save->execute($bank, $request->payload());
            $this->logSubject($updated);

            return new BankResource($updated);
        }, action: $network ? 'banking.network_banks.update' : 'banking.banks.update');
    }
}
