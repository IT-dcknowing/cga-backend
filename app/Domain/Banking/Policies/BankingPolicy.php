<?php

namespace App\Domain\Banking\Policies;

use App\Domain\Banking\Models\Bank;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Enums\OrganizationType;
use App\Domain\Users\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;

/**
 * Bancabilité (PRD §3.3, M18, décision 0022), une fois le module activé pour le CGA (RG-BNK-00, contrôlé avant par
 * le middleware « banking ») :
 * - CGA : portefeuille, dossiers, banques locales et demandes avec banking.manage (gérant, expert-comptable,
 *   comptables), sur les dossiers que l'agent voit (portefeuille Cabinet avec members.cabinet.view) ;
 * - adhérent : « Ma bancabilité » avec member.banking.view, consentement réservé à l'accès principal
 *   (member.banking.consent, verrouillée) ;
 * - CNCGA : paramétrage commun au réseau (pièces, banques sous convention, recalcul) avec network_settings.manage,
 *   sans aucune donnée nominative d'adhérent.
 */
class BankingPolicy
{
    public function __construct(private readonly TenantContext $context) {}

    public function viewPortfolio(User $user): bool
    {
        return $this->inCga() && $this->context->memberId() === null && $this->context->allows('banking.manage');
    }

    public function manageDossier(User $user, Member $member): bool
    {
        return $this->viewPortfolio($user) && Gate::forUser($user)->allows('view', $member);
    }

    public function manageLocalBanks(User $user): bool
    {
        return $this->viewPortfolio($user);
    }

    /**
     * Un partenaire local du centre ; une banque du réseau ne se modifie que depuis le CNCGA.
     */
    public function updateLocalBank(User $user, Bank $bank): bool
    {
        return $this->manageLocalBanks($user) && $bank->organization_id === $this->context->organizationId();
    }

    public function viewOwn(User $user): bool
    {
        return $this->inCga() && $this->context->memberId() !== null && $this->context->allows('member.banking.view');
    }

    public function consentOwn(User $user): bool
    {
        return $this->inCga() && $this->context->memberId() !== null && $this->context->allows('member.banking.consent');
    }

    public function manageNetwork(User $user): bool
    {
        return $this->context->has()
            && in_array($this->context->organizationType(), [OrganizationType::Cncga, OrganizationType::Platform], true)
            && $this->context->allows('network_settings.manage');
    }

    private function inCga(): bool
    {
        return $this->context->has() && $this->context->organizationType() === OrganizationType::Cga;
    }
}
