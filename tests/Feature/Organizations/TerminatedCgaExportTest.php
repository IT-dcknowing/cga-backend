<?php

use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Members\Models\Member;
use App\Domain\Obligations\Models\MemberObligation;
use App\Domain\Obligations\Models\ObligationInstance;
use App\Domain\Organizations\Actions\ExportTerminatedCgaArchive;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Payments\Models\MemberPayment;
use App\Domain\Users\Models\User;
use App\Support\Files\StorageService;
use App\Support\Tenancy\Tenancy;
use Illuminate\Support\Facades\Storage;

test('RG-ORG-07 : export complet d un CGA résilié avec archive ZIP', function (): void {
    Storage::fake('private');

    $org = Organization::factory()->create([
        'name' => 'CGA Départ',
        'sigle' => 'CDP',
        'email' => 'cdp@example.ci',
        'phone_1' => '+22501020304',
        'address' => 'Abidjan',
        'city' => 'Abidjan',
    ]);

    $admin = User::factory()->create();

    Member::factory()->active()->create([
        'organization_id' => $org->id,
        'company_name' => 'Client CGA 1',
    ]);

    $action = app(ExportTerminatedCgaArchive::class);
    $archiveFile = $action->execute($org, $admin);

    expect($archiveFile)->not->toBeNull();
    expect($archiveFile->original_name)->toContain('archive-resiliation-CDP');
    expect($archiveFile->mime_type)->toBe('application/zip');

    // Vérification du contenu du ZIP
    $zipPath = tempnam(sys_get_temp_dir(), 'test_zip_');
    file_put_contents($zipPath, Storage::disk('private')->get($archiveFile->path));

    $zip = new ZipArchive;
    expect($zip->open($zipPath))->toBeTrue();
    expect($zip->locateName('adherents.csv'))->not->toBeFalse();
    expect($zip->locateName('paiements.csv'))->not->toBeFalse();
    expect($zip->locateName('obligations.csv'))->not->toBeFalse();

    $content = $zip->getFromName('adherents.csv');
    expect($content)->toContain('Client CGA 1');

    $zip->close();
    @unlink($zipPath);
});

test('RG-ORG-07 et 02-TRD §6.7 A05 : l archive reprend paiements, obligations et PDF ; aucune saisie n y devient une formule', function (): void {
    Storage::fake('private');
    $org = Organization::factory()->create(['sigle' => 'CDF']);
    $member = Member::factory()->active()->create(['organization_id' => $org->id, 'company_name' => '=HYPERLINK("http://pirate.example")']);
    Tenancy::bypass(function () use ($member, $org): void {
        MemberPayment::factory()->create(['member_id' => $member->id, 'reference' => '@SUM(1+1)']);
        ObligationInstance::factory()->create(['member_obligation_id' => MemberObligation::factory()->create(['member_id' => $member->id])->id, 'label' => 'Patente']);
        $pdf = app(StorageService::class)->store("%PDF-1.4\n%%EOF\n", 'contrat.pdf', 'documents', $org->id);
        GeneratedDocument::factory()->create(['member_id' => $member->id, 'pdf_file_id' => $pdf->id]);
    }, 'Données de test de l\'archive.');

    $archive = app(ExportTerminatedCgaArchive::class)->execute($org, User::factory()->create());
    $zipPath = tempnam(sys_get_temp_dir(), 'test_zip_');
    file_put_contents($zipPath, Storage::disk('private')->get($archive->path));
    $zip = new ZipArchive;
    $zip->open($zipPath);

    expect($zip->getFromName('adherents.csv'))->toContain('"\'=HYPERLINK(""http://pirate.example"")"')
        ->and($zip->getFromName('paiements.csv'))->toContain("'@SUM(1+1)")
        ->and($zip->getFromName('obligations.csv'))->toContain('Patente');
    $pdfs = array_filter(range(0, $zip->numFiles - 1), static fn (int $index): bool => str_starts_with((string) $zip->getNameIndex($index), 'documents/'));
    expect($pdfs)->toHaveCount(1);

    $zip->close();
    @unlink($zipPath);
});
