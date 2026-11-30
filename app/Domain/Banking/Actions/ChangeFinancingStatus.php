<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Members\Models\Member;
use App\Support\Http\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

/**
 * Changement de statut d'une demande de financement avec son motif (F-BNK-05) : en préparation, déposée, accordée
 * ou rejetée. Le CGA saisit ce que la banque lui a dit : la plateforme ne décide rien. Consentement en cours exigé
 * (RG-BNK-01) ; avant / après tracé (FinancingRequest est Auditable).
 */
class ChangeFinancingStatus
{
    public function __construct(private readonly BankingDossier $dossier) {}

    /**
     * @throws BusinessRuleException banking_consent_required, financing_status_unchanged
     */
    public function execute(FinancingRequest $request, FinancingStatus $status, string $reason): FinancingRequest
    {
        return DB::transaction(function () use ($request, $status, $reason): FinancingRequest {
            $request = FinancingRequest::query()->lockForUpdate()->findOrFail($request->id);
            $this->dossier->ensureConsent(Member::query()->findOrFail($request->member_id));
            if ($request->status === $status) {
                throw new BusinessRuleException('financing_status_unchanged');
            }

            $request->status = $status;
            $request->decision_reason = $reason;
            $request->save();

            return $request->load('bank');
        });
    }
}
