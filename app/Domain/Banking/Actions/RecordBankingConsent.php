<?php

namespace App\Domain\Banking\Actions;

use App\Domain\Banking\Enums\ConsentMethod;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Members\Models\Member;
use App\Domain\Users\Models\Membership;
use App\Support\Config\SettingsService;
use App\Support\Files\StorageService;
use App\Support\Http\Exceptions\BusinessRuleException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Consentement au dossier bancaire (F-BNK-01, RG-BNK-01) : donné en ligne par l'accès principal de l'adhérent, ou
 * recueilli par écrit par le CGA, qui dépose l'accord signé. Date, auteur, pièce et texte accepté (avec son
 * empreinte) sont gardés ; un seul consentement en cours par dossier. Après un retrait, un nouveau consentement
 * dégèle le dossier.
 */
class RecordBankingConsent
{
    public function __construct(
        private readonly BankingDossier $dossier,
        private readonly SettingsService $settings,
        private readonly StorageService $storage,
    ) {}

    /**
     * @throws BusinessRuleException member_closed, banking_consent_exists
     */
    public function execute(Member $member, ConsentMethod $method, Membership $actor, ?UploadedFile $proof = null): BankingConsent
    {
        if ($method === ConsentMethod::Written && $proof === null) {
            throw new LogicException('Un accord écrit exige la pièce signée.');
        }

        return DB::transaction(function () use ($member, $method, $actor, $proof): BankingConsent {
            $member = Member::query()->lockForUpdate()->findOrFail($member->id);
            $this->dossier->ensureOpen($member);
            if ($this->dossier->activeConsent($member) !== null) {
                throw new BusinessRuleException('banking_consent_exists');
            }

            $text = (string) $this->settings->get('banking.consent_text');
            $consent = new BankingConsent;
            $consent->organization_id = $member->organization_id;
            $consent->member_id = $member->id;
            $consent->method = $method;
            $consent->given_by_user_id = $method === ConsentMethod::Online ? $actor->user_id : null;
            $consent->recorded_by_user_id = $actor->user_id;
            $consent->proof_file_id = $proof === null ? null : $this->storage->storeUpload($proof, 'banking', $member->organization_id, $actor->user_id)->id;
            $consent->consent_text = $text;
            $consent->consent_text_sha256 = hash('sha256', $text);
            $consent->given_at = now()->toImmutable();
            $consent->save();

            return $consent;
        });
    }
}
