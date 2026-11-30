<?php

namespace App\Domain\Banking\Jobs;

use App\Domain\Audit\Enums\ActivityResult;
use App\Domain\Banking\Actions\ComputeBankingScore;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Members\Models\Member;
use App\Support\Http\Exceptions\BusinessRuleException;
use App\Support\Logging\ActivityLogger;
use App\Support\Tenancy\Tenancy;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * « Recalculer tous les scores » (RG-BNK-04) : applique le paramétrage du réseau en vigueur à chaque dossier qui a
 * déjà un score et un consentement en cours, dans tous les CGA, avec le niveau de conformité et l'avis bancaire de
 * son dernier score. Les scores passés sont gardés : chaque recalcul crée un nouveau score. Un dossier gelé entre-
 * temps est passé et noté au journal. Le Job s'exécute hors cloisonnement (contournement journalisé) et ne renvoie
 * aucune donnée nominative au CNCGA : seul le nombre de scores recalculés est journalisé.
 */
class RecalculateBankingScores implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    private const CHUNK = 200;

    public int $tries = 1;

    public function __construct(public readonly string $launchedBy) {}

    public function uniqueId(): string
    {
        return 'banking-recalculation';
    }

    public function handle(ComputeBankingScore $compute, ActivityLogger $activity): void
    {
        Tenancy::bypass(function () use ($compute, $activity): void {
            $computed = 0;
            $skipped = 0;
            Member::query()
                ->whereIn('id', BankingConsent::query()->whereNull('withdrawn_at')->select('member_id'))
                ->whereIn('id', BankingScore::query()->select('member_id'))
                ->chunkById(self::CHUNK, function ($members) use ($compute, $activity, &$computed, &$skipped): void {
                    foreach ($members as $member) {
                        /** @var Member $member */
                        $latest = BankingScore::query()->where('member_id', $member->id)->latest('computed_at')->latest('id')->firstOrFail();
                        try {
                            $compute->execute($member, $latest->compliance_level, $latest->bank_opinion, $this->launchedBy);
                            $computed++;
                        } catch (BusinessRuleException $exception) {
                            $skipped++;
                            $activity->record('banking.recalculation_skipped', ActivityResult::BusinessError, [
                                'user_id' => $this->launchedBy,
                                'subject_type' => $member->getMorphClass(),
                                'subject_id' => $member->id,
                                'error_code' => $exception->errorCode,
                            ]);
                        }
                    }
                });

            $activity->record('banking.recalculation_finished', ActivityResult::Success, [
                'user_id' => $this->launchedBy,
                'params' => ['computed' => $computed, 'skipped' => $skipped],
            ]);
        }, 'Recalcul de tous les scores de bancabilité du réseau (RG-BNK-04).');
    }
}
