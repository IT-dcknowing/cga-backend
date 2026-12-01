<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Audit\Enums\ActivityResult;
use App\Domain\Documents\Enums\DocumentStatus;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Models\Membership;
use App\Support\Http\Exceptions\BusinessRuleException;
use App\Support\Logging\ActivityLogger;
use App\Support\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Collection;

/**
 * Relance groupée des documents « en échec » (02-TRD §8.2, commande documents:retry-failed), par
 * l'exploitant, une fois la cause de l'échec réglée (conversion PDF rétablie, par exemple). Chaque
 * document repasse par RetryDocument : même numéro, même code de vérification, Job GenerateDocument
 * dans l'espace de celui qui l'avait demandé. Tous les CGA (contournement journalisé). Un document
 * dont l'auteur n'a plus de rattachement à son centre, ou qui n'est plus en échec au moment de la
 * relance, est laissé tel quel et journalisé.
 */
class RetryFailedDocuments
{
    public function __construct(
        private readonly RetryDocument $retry,
        private readonly ActivityLogger $activity,
    ) {}

    /**
     * @return array{retried: int, skipped: int}
     */
    public function execute(): array
    {
        return Tenancy::bypass(function (): array {
            $retried = 0;
            $skipped = 0;

            GeneratedDocument::query()
                ->where('status', DocumentStatus::Failed)
                ->orderBy('id')
                ->chunkById((int) config('queue-jobs.generate_document.retry_chunk'), function (Collection $documents) use (&$retried, &$skipped): void {
                    /** @var GeneratedDocument $document */
                    foreach ($documents as $document) {
                        $this->retryOne($document) ? $retried++ : $skipped++;
                    }
                });

            return ['retried' => $retried, 'skipped' => $skipped];
        }, 'Commande documents:retry-failed : relance des documents en échec dans tous les CGA (02-TRD §8.2).');
    }

    private function retryOne(GeneratedDocument $document): bool
    {
        $requester = $this->requester($document);
        if ($requester === null) {
            $this->skipped($document, 'requester_missing');

            return false;
        }

        try {
            $this->retry->execute($document, $requester);
        } catch (BusinessRuleException $exception) {
            $this->skipped($document, $exception->errorCode);

            return false;
        }

        return true;
    }

    /**
     * Rattachement de l'auteur du document à son centre, de préférence encore actif.
     */
    private function requester(GeneratedDocument $document): ?Membership
    {
        if ($document->generated_by === null) {
            return null;
        }

        $memberships = Membership::query()
            ->where('user_id', $document->generated_by)
            ->where('organization_id', $document->organization_id)
            ->get();

        return $memberships->first(static fn (Membership $membership): bool => $membership->status === MembershipStatus::Active)
            ?? $memberships->first();
    }

    private function skipped(GeneratedDocument $document, string $code): void
    {
        $this->activity->record('documents.retry_skipped', ActivityResult::BusinessError, [
            'actor_type' => 'system',
            'actor_label' => 'system:console',
            'organization_id' => $document->organization_id,
            'subject_type' => $document->getMorphClass(),
            'subject_id' => (string) $document->getKey(),
            'error_code' => $code,
        ]);
    }
}
