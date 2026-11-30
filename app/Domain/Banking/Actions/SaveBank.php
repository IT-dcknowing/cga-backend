<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Enums\BankAgreementStatus;
use App\Domain\Banking\Models\Bank;
use Illuminate\Support\Facades\DB;

/**
 * Banque partenaire (F-BNK-04) : banque sous convention réseau (organisation nulle, CNCGA) ou partenaire local d'un
 * CGA. L'organisation est fixée par le serveur à la création et ne change jamais ; une banque se désactive (elle
 * reste sur les demandes passées), elle ne se supprime pas. Avant / après tracé (Bank est Auditable).
 */
class SaveBank
{
    /**
     * @param  array{name: string, agreement_status: BankAgreementStatus, offers: string|null, active?: bool}  $data
     * @param  string|null  $organizationId  CGA du partenaire local, nul pour une banque du réseau (création seulement)
     */
    public function execute(?Bank $bank, array $data, ?string $organizationId = null): Bank
    {
        return DB::transaction(function () use ($bank, $data, $organizationId): Bank {
            if ($bank === null) {
                $bank = new Bank;
                $bank->organization_id = $organizationId;
                $bank->active = true;
            } else {
                $bank = Bank::query()->lockForUpdate()->findOrFail($bank->id);
            }
            $bank->name = $data['name'];
            $bank->agreement_status = $data['agreement_status'];
            $bank->offers = $data['offers'];
            if (array_key_exists('active', $data)) {
                $bank->active = $data['active'];
            }
            $bank->save();

            return $bank;
        });
    }
}
