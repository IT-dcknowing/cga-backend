<?php

namespace App\Console\Commands;

use App\Domain\Documents\Actions\RetryFailedDocuments;
use Illuminate\Console\Command;

/**
 * Relance groupée des documents « en échec » (02-TRD §8.2), lancée à la main par l'exploitant une
 * fois la cause de l'échec réglée. Jamais planifiée : relancer sans avoir réglé la cause ferait
 * seulement échouer les documents de nouveau.
 */
class RetryFailedDocumentsCommand extends Command
{
    protected $signature = 'documents:retry-failed';

    protected $description = 'Relance la production de tous les documents en échec (même numéro, même code de vérification)';

    public function handle(RetryFailedDocuments $retry): int
    {
        $result = $retry->execute();

        $this->info(__('documents.retry_failed.done', ['retried' => $result['retried'], 'skipped' => $result['skipped']]));

        return self::SUCCESS;
    }
}
