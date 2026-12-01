<?php

use App\Domain\Audit\Models\ActivityLog;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Documents\Actions\RetryDocument;
use App\Domain\Documents\Enums\DocumentStatus;
use App\Domain\Documents\Jobs\GenerateDocument;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Users\Enums\MembershipStatus;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Domain\Users\Models\User;
use App\Support\Http\Exceptions\BusinessRuleException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;

/*
 * Relance groupée des documents « en échec » (02-TRD §8.2, commande documents:retry-failed) : chaque
 * document en échec de chaque CGA repart en production avec son numéro et son code de vérification,
 * dans l'espace de son auteur ; les autres documents ne bougent pas ; un document sans auteur rattaché
 * à son centre, ou qui n'est plus en échec, est laissé tel quel et journalisé.
 */

beforeEach(function () {
    Queue::fake();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function documentOf(Membership $author, DocumentStatus $status, array $attributes = []): GeneratedDocument
{
    return GeneratedDocument::factory()->create([
        'member_id' => validatedMember($author)->id,
        'status' => $status,
        'generated_by' => $author->user_id,
        ...$status === DocumentStatus::Cancelled ? ['cancelled_at' => now(), 'cancel_reason' => 'Erreur'] : [],
        ...$attributes,
    ]);
}

it('relance tous les documents en échec de tous les centres, avec leur numéro et leur code, dans l\'espace de leur auteur', function () {
    $first = documentAgent();
    $second = documentAgent();
    $failed = documentOf($first, DocumentStatus::Failed, ['number' => 'CTR-A-2026-00001']);
    $otherCentre = documentOf($second, DocumentStatus::Failed);
    $valid = documentOf($first, DocumentStatus::Valid);
    $generating = documentOf($first, DocumentStatus::Generating);
    $cancelled = documentOf($first, DocumentStatus::Cancelled);
    $token = $failed->verification_token;

    expect(Artisan::call('documents:retry-failed'))->toBe(0)
        ->and(Artisan::output())->toContain('2 document(s) relancé(s), 0 laissé(s) en échec');

    expect(storedDocument($failed->id)->status)->toBe(DocumentStatus::Generating)
        ->and(storedDocument($failed->id)->number)->toBe('CTR-A-2026-00001')
        ->and(storedDocument($failed->id)->verification_token)->toBe($token)
        ->and(storedDocument($otherCentre->id)->status)->toBe(DocumentStatus::Generating)
        ->and(storedDocument($valid->id)->status)->toBe(DocumentStatus::Valid)
        ->and(storedDocument($generating->id)->status)->toBe(DocumentStatus::Generating)
        ->and(storedDocument($cancelled->id)->status)->toBe(DocumentStatus::Cancelled);
    Queue::assertPushedOn('documents', GenerateDocument::class, fn (GenerateDocument $job): bool => $job->documentId === $failed->id && $job->membershipId === $first->id);
    Queue::assertPushedOn('documents', GenerateDocument::class, fn (GenerateDocument $job): bool => $job->documentId === $otherCentre->id && $job->membershipId === $second->id);
    Queue::assertPushed(GenerateDocument::class, 2);
});

it('reprend le rattachement encore actif de l\'auteur, à défaut son rattachement désactivé', function () {
    $author = documentAgent();
    $author->status = MembershipStatus::Disabled;
    $author->save();
    $active = Membership::factory()->role(Role::CgaAccountant)->create(['user_id' => $author->user_id, 'organization_id' => $author->organization_id]);
    $withActive = documentOf($author, DocumentStatus::Failed);
    $onlyDisabled = documentAgent();
    $onlyDisabled->status = MembershipStatus::Disabled;
    $onlyDisabled->save();
    $withDisabled = documentOf($onlyDisabled, DocumentStatus::Failed);

    Artisan::call('documents:retry-failed');

    Queue::assertPushed(GenerateDocument::class, fn (GenerateDocument $job): bool => $job->documentId === $withActive->id && $job->membershipId === $active->id);
    Queue::assertPushed(GenerateDocument::class, fn (GenerateDocument $job): bool => $job->documentId === $withDisabled->id && $job->membershipId === $onlyDisabled->id);
});

it('laisse en échec, et journalise, un document dont l\'auteur n\'a plus de rattachement à son centre', function () {
    $agent = documentAgent();
    $anonymous = documentOf($agent, DocumentStatus::Failed, ['generated_by' => null]);
    $elsewhere = documentOf($agent, DocumentStatus::Failed, ['generated_by' => User::factory()->create()->id]);

    Artisan::call('documents:retry-failed');

    expect(Artisan::output())->toContain('0 document(s) relancé(s), 2 laissé(s) en échec')
        ->and(storedDocument($anonymous->id)->status)->toBe(DocumentStatus::Failed)
        ->and(storedDocument($elsewhere->id)->status)->toBe(DocumentStatus::Failed);
    Queue::assertNothingPushed();
    foreach ([$anonymous, $elsewhere] as $document) {
        expect(ActivityLog::query()
            ->where('action', 'documents.retry_skipped')
            ->where('result', 'business_error')
            ->where('error_code', 'requester_missing')
            ->where('actor_type', 'system')
            ->where('organization_id', $agent->organization_id)
            ->where('subject_id', $document->id)
            ->exists())->toBeTrue();
    }
});

it('laisse, et journalise, un document qui n\'est plus en échec au moment de sa relance', function () {
    $agent = documentAgent();
    $document = documentOf($agent, DocumentStatus::Failed);
    $this->mock(RetryDocument::class, fn ($mock) => $mock->shouldReceive('execute')->once()->andThrow(new BusinessRuleException('document_not_failed')));

    Artisan::call('documents:retry-failed');

    expect(Artisan::output())->toContain('0 document(s) relancé(s), 1 laissé(s) en échec')
        ->and(ActivityLog::query()->where('action', 'documents.retry_skipped')->where('error_code', 'document_not_failed')->where('subject_id', $document->id)->exists())->toBeTrue();
});

it('lit les documents par lots de la taille paramétrée, et journalise le contournement du cloisonnement avec son motif', function () {
    config(['queue-jobs.generate_document.retry_chunk' => 1]);
    $agent = documentAgent();
    foreach (range(1, 3) as $ignored) {
        documentOf($agent, DocumentStatus::Failed);
    }

    Artisan::call('documents:retry-failed');

    Queue::assertPushed(GenerateDocument::class, 3);
    expect(AuditLog::query()->where('event', 'tenancy_bypass')->get()
        ->contains(fn (AuditLog $log): bool => str_starts_with((string) ($log->context['reason'] ?? ''), 'Commande documents:retry-failed')))->toBeTrue();
});
