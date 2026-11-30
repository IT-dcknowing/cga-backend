<?php

namespace App\Domain\Banking\Http\Requests\Concerns;

use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Members\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * Dossier de la route /api/v1/cga/members/{member}/banking/…, déjà cherché dans le centre de l'espace actif, et
 * droit de gérer son dossier bancaire (banking.manage, dossier visible par l'agent).
 */
trait RouteBankingMember
{
    /**
     * @throws AuthorizationException route sans dossier
     */
    public function member(): Member
    {
        $member = $this->route('member');

        return $member instanceof Member ? $member : throw new AuthorizationException;
    }

    public function authorize(): bool
    {
        return Gate::allows('manageDossier', [BankingConsent::class, $this->member()]);
    }
}
