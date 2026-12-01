<?php

namespace App\Domain\Members\Actions;

use App\Domain\Members\Models\Member;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Models\Membership;
use App\Support\Http\Exceptions\BusinessRuleException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * « Prolonger la consultation » d'un adhérent radié (RG-ADH-12, Q38 : « prolongeable sur demande au CGA »).
 * Après la radiation, ses accès en ligne passent en consultation seule jusqu'à un terme (members.read_only_months) ;
 * le gérant repousse ce terme pour tous les accès encore en consultation du dossier. Un accès déjà fermé au terme
 * ne se rouvre pas ici. La modification de chaque accès est historisée avant / après (Auditable).
 */
class ExtendReadOnlyAccess
{
    /**
     * @return Collection<int, Membership> accès prolongés
     *
     * @throws BusinessRuleException no_read_only_access
     * @throws ValidationException date qui ne dépasse pas le terme actuel
     */
    public function execute(Member $member, CarbonImmutable $until): Collection
    {
        return DB::transaction(function () use ($member, $until): Collection {
            $accesses = Membership::query()
                ->where('member_id', $member->id)
                ->where('status', MembershipStatus::ReadOnly)
                ->lockForUpdate()
                ->get();
            if ($accesses->isEmpty()) {
                throw new BusinessRuleException('no_read_only_access');
            }

            $current = $accesses->max(static fn (Membership $access): ?string => $access->read_only_until?->toDateString());
            if (is_string($current) && $until->toDateString() <= $current) {
                throw ValidationException::withMessages([
                    'until' => __('members.accesses.until_after_current', ['date' => CarbonImmutable::parse($current)->format('d/m/Y')]),
                ]);
            }

            foreach ($accesses as $access) {
                $access->read_only_until = $until;
                $access->save();
            }

            return $accesses;
        });
    }
}
