<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Data\DocumentRequest;
use App\Domain\Documents\Enums\DocumentType;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Models\Membership;
use App\Support\Http\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\DB;

/**
 * « Produire le dossier PDF » (F-BNK-06) : dossier bancaire de l'adhérent tiré de son dernier score (critères,
 * note), de l'état de ses pièces et, s'il est produit pour une demande de financement, de la banque, de l'objet et
 * du montant ; produit par la chaîne documentaire avec le cachet de vérification (QR code), remis par le CGA à la
 * banque. Document de travail du centre : il n'est pas montré dans l'espace de l'adhérent. Consentement en cours et
 * score exigés.
 */
class ProduceBankingFile
{
    public function __construct(
        private readonly BankingDossier $dossier,
        private readonly IssueDocument $issue,
    ) {}

    /**
     * @throws BusinessRuleException member_closed, banking_consent_required, banking_score_required, cga_profile_incomplete, template_missing
     */
    public function execute(Member $member, ?FinancingRequest $request, Membership $requester): GeneratedDocument
    {
        return DB::transaction(function () use ($member, $request, $requester): GeneratedDocument {
            $this->issue->ensureProfileComplete($requester->organization_id);
            $member = Member::query()->lockForUpdate()->findOrFail($member->id);
            $this->dossier->ensureOpen($member);
            $this->dossier->ensureConsent($member);
            $score = $this->dossier->latestScore($member) ?? throw new BusinessRuleException('banking_score_required');

            $document = $this->issue->execute(new DocumentRequest(
                type: DocumentType::BankingFile,
                title: (string) __('documents.banking_file_title', ['member' => $member->company_name, 'date' => today()->format('d/m/Y')]),
                memberId: $member->id,
                visibleToMember: false,
                sourceType: $request === null ? 'banking_score' : 'financing_request',
                sourceId: $request === null ? $score->id : $request->id,
            ), $requester);

            if ($request !== null) {
                $request = FinancingRequest::query()->lockForUpdate()->findOrFail($request->id);
                $request->file_document_id = $document->id;
                $request->save();
            }

            return $document;
        });
    }
}
