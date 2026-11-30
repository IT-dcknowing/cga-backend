<?php

use App\Domain\Banking\Enums\BankingPieceStatus;
use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Enums\DossierStatus;
use App\Domain\Banking\Models\Bank;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingPiece;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Support\BankingDossier;
use App\Domain\Documents\Enums\DocumentStatus;
use App\Domain\Documents\Enums\DocumentType;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Members\Enums\MemberStatus;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Support\Config\SettingsService;
use App\Support\Tenancy\Tenancy;
use Carbon\CarbonImmutable;
use Database\Seeders\BankingPieceTypeSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
 * Dossier bancaire d'un adhérent (06-IMPLEMENTATION-PLAN étape 10.2, PRD M18, décision 0022) : consentement écrit
 * recueilli par le CGA et retrait (RG-BNK-01), dossier gelé sans consentement en cours, pièces paramétrées et leurs
 * expirations (RG-BNK-02), état du dossier, module invisible si désactivé (RG-BNK-00), droits et cloisonnement.
 */

function bkCentre(bool $enabled = true): Organization
{
    return Organization::factory()->profileComplete()->create(['banking_enabled' => $enabled]);
}

function bkAgent(Organization $cga, Role $role = Role::CgaManager): Membership
{
    return Membership::factory()->role($role)->create(['organization_id' => $cga->id]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function bkMember(Organization $cga, array $attributes = []): Member
{
    return Member::factory()->active()->create(['organization_id' => $cga->id, ...$attributes]);
}

function bkConsent(Member $member): BankingConsent
{
    return BankingConsent::factory()->create(['member_id' => $member->id]);
}

function bkPdf(string $name = 'piece.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% pièce de test\n%%EOF");
}

function bkType(string $code): BankingPieceType
{
    return BankingPieceType::query()->where('code', $code)->sole();
}

function bkUrl(Member $member, string $path = ''): string
{
    return "/api/v1/cga/members/{$member->id}/banking".$path;
}

beforeEach(function () {
    Storage::fake();
    $this->travelTo('2026-11-28 10:00:00');
    $this->seed(BankingPieceTypeSeeder::class);
    $this->cga = bkCentre();
    $this->manager = bkAgent($this->cga);
    $this->member = bkMember($this->cga, ['company_name' => 'BOUTIQUE ESSAI']);
});

describe('module activé par CGA (RG-BNK-00)', function () {
    it('RG-BNK-00 · onglet invisible (404) dans un CGA où le module est désactivé', function () {
        $cga = bkCentre(false);
        $member = bkMember($cga);

        inSpace(bkAgent($cga))->getJson(bkUrl($member))->assertNotFound();
        inSpace(bkAgent($cga))->postJson(bkUrl($member, '/consent'), ['proof' => bkPdf()])->assertNotFound();
        inSpace(bkAgent($cga))->getJson('/api/v1/cga/banking')->assertNotFound();
    });
});

describe('consentement (F-BNK-01, RG-BNK-01)', function () {
    it('RG-BNK-01 · sans consentement, rien n\'est constitué : seul l\'enregistrement du consentement est proposé', function () {
        inSpace($this->manager)->getJson(bkUrl($this->member))->assertOk()
            ->assertJsonPath('data.member.company_name', 'BOUTIQUE ESSAI')
            ->assertJsonPath('data.consent', null)
            ->assertJsonPath('data.consent_active', false)
            ->assertJsonPath('data.frozen', false)
            ->assertJsonPath('data.pieces', [])
            ->assertJsonPath('data.score', null)
            ->assertJsonPath('data.dossier_status', null)
            ->assertJsonPath('data.can.record_consent', true)
            ->assertJsonPath('data.can.upload', false)
            ->assertJsonPath('data.consent_text', app(SettingsService::class)->get('banking.consent_text'));
    });

    it('RG-BNK-01 · le CGA enregistre l\'accord écrit avec la pièce signée : date, auteur, texte accepté et empreinte', function () {
        $response = inSpace($this->manager)->post(bkUrl($this->member, '/consent'), ['proof' => bkPdf('accord-signe.pdf')], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.method', 'written')
            ->assertJsonPath('data.method_label', 'Accord écrit déposé par le CGA')
            ->assertJsonPath('data.active', true)
            ->assertJsonPath('data.given_by', null)
            ->assertJsonPath('data.recorded_by', $this->manager->user->fullName())
            ->assertJsonPath('data.proof.name', 'accord-signe.pdf');

        $consent = Tenancy::bypass(fn () => BankingConsent::query()->sole(), 'Test.');
        $text = (string) app(SettingsService::class)->get('banking.consent_text');
        expect($consent->consent_text)->toBe($text)
            ->and($consent->consent_text_sha256)->toBe(hash('sha256', $text))
            ->and($consent->recorded_by_user_id)->toBe($this->manager->user_id)
            ->and($consent->given_at->toDateString())->toBe('2026-11-28')
            ->and($response->json('data.proof.url'))->toContain('/files/');
        $this->assertDatabaseHas('activity_logs', ['action' => 'banking.consent.record', 'user_id' => $this->manager->user_id]);

        inSpace($this->manager)->post(bkUrl($this->member, '/consent'), ['proof' => bkPdf()], ['Accept' => 'application/json'])
            ->assertConflict()->assertJsonPath('code', 'banking_consent_exists');
    });

    it('RG-BNK-01 · l\'accord écrit exige une pièce PDF, JPG ou PNG (422)', function () {
        inSpace($this->manager)->postJson(bkUrl($this->member, '/consent'), [])->assertUnprocessable()->assertJsonValidationErrors('proof');
        inSpace($this->manager)->post(bkUrl($this->member, '/consent'), ['proof' => UploadedFile::fake()->createWithContent('accord.txt', 'texte simple')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
    });

    it('RG-BNK-01 · aucune constitution du dossier sans consentement : pièce, score, demande et PDF refusés (409)', function () {
        $bank = Bank::factory()->create();

        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.bkType('rccm_statutes')->id), ['file' => bkPdf()], ['Accept' => 'application/json'])
            ->assertConflict()->assertJsonPath('code', 'banking_consent_required');
        inSpace($this->manager)->postJson(bkUrl($this->member, '/score'), ['compliance_level' => 'compliant', 'bank_opinion' => null])
            ->assertConflict()->assertJsonPath('code', 'banking_consent_required');
        inSpace($this->manager)->postJson(bkUrl($this->member, '/requests'), ['bank_id' => $bank->id, 'purpose' => 'Fonds de roulement', 'amount' => 1_000_000, 'requested_on' => '2026-11-28'])
            ->assertConflict()->assertJsonPath('code', 'banking_consent_required');
        inSpace($this->manager)->postJson(bkUrl($this->member, '/file'), [])
            ->assertConflict()->assertJsonPath('code', 'banking_consent_required');
    });

    it('RG-BNK-01 · retrait : dossier gelé, lisible par le CGA ; un nouveau consentement le dégèle', function () {
        bkConsent($this->member);
        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.bkType('rccm_statutes')->id), ['file' => bkPdf()], ['Accept' => 'application/json'])->assertCreated();

        inSpace($this->manager)->deleteJson(bkUrl($this->member, '/consent'))->assertOk()
            ->assertJsonPath('data.active', false)
            ->assertJsonPath('data.withdrawn_at', '2026-11-28T10:00:00Z');

        inSpace($this->manager)->getJson(bkUrl($this->member))->assertOk()
            ->assertJsonPath('data.consent_active', false)
            ->assertJsonPath('data.frozen', true)
            ->assertJsonPath('data.pieces.0.status', 'available')
            ->assertJsonPath('data.can.upload', false)
            ->assertJsonPath('data.can.record_consent', true);
        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.bkType('tax_existence')->id), ['file' => bkPdf()], ['Accept' => 'application/json'])
            ->assertConflict()->assertJsonPath('code', 'banking_consent_required');
        inSpace($this->manager)->deleteJson(bkUrl($this->member, '/consent'))->assertConflict()->assertJsonPath('code', 'banking_consent_missing');

        inSpace($this->manager)->post(bkUrl($this->member, '/consent'), ['proof' => bkPdf()], ['Accept' => 'application/json'])->assertCreated();
        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.bkType('tax_existence')->id), ['file' => bkPdf()], ['Accept' => 'application/json'])->assertCreated();
        expect(Tenancy::bypass(fn () => BankingConsent::query()->where('member_id', $this->member->id)->count(), 'Test.'))->toBe(2);
    });

    it('refuse le consentement d\'un dossier radié ou clos (409)', function () {
        $closed = bkMember($this->cga, ['status' => MemberStatus::Closed]);

        inSpace($this->manager)->post(bkUrl($closed, '/consent'), ['proof' => bkPdf()], ['Accept' => 'application/json'])
            ->assertConflict()->assertJsonPath('code', 'member_closed');
    });
});

describe('pièces et expirations (F-BNK-02, RG-BNK-02)', function () {
    beforeEach(function () {
        bkConsent($this->member);
    });

    it('RG-BNK-02 · attestation de régularité fiscale : date de délivrance exigée, valable 3 mois, expirée ensuite', function () {
        $type = bkType('tax_regularity');

        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$type->id), ['file' => bkPdf()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('issued_on');
        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$type->id), ['file' => bkPdf(), 'issued_on' => '2026-12-01'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('issued_on');

        $dossier = inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$type->id), ['file' => bkPdf('regularite.pdf'), 'issued_on' => '2026-10-15'], ['Accept' => 'application/json'])
            ->assertCreated();
        $piece = collect($dossier->json('data.pieces'))->firstWhere('type.code', 'tax_regularity');
        expect($piece)->toMatchArray(['status' => 'available', 'issued_on' => '2026-10-15', 'expires_at' => '2027-01-15', 'source' => 'upload'])
            ->and($piece['file']['name'])->toBe('regularite.pdf');

        $this->travelTo('2027-01-16 08:00:00');
        // Deux mois plus tard, la session de test a expiré par inactivité : elle est rouverte.
        $this->flushSession();
        $piece = collect(inSpace($this->manager)->getJson(bkUrl($this->member))->json('data.pieces'))->firstWhere('type.code', 'tax_regularity');
        expect($piece['status'])->toBe('expired');

        // Une pièce déjà périmée au dépôt est enregistrée « expirée » ; un nouveau dépôt remplace le précédent.
        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$type->id), ['file' => bkPdf(), 'issued_on' => '2026-06-01'], ['Accept' => 'application/json'])->assertCreated();
        $stored = Tenancy::bypass(fn () => BankingPiece::query()->where('piece_type_id', $type->id)->sole(), 'Test.');
        expect($stored->status)->toBe(BankingPieceStatus::Expired)->and($stored->uploaded_by)->toBe($this->manager->user_id);
    });

    it('RG-BNK-02 · états financiers suivis par millésime : exercice exigé, N-1 valable, plus ancien expiré', function () {
        $n1 = bkType('financial_statements_n1');
        $n2 = bkType('financial_statements_n2');

        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$n1->id), ['file' => bkPdf()], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('fiscal_year');
        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$n1->id), ['file' => bkPdf(), 'fiscal_year' => 2027], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('fiscal_year');

        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$n1->id), ['file' => bkPdf(), 'fiscal_year' => 2025], ['Accept' => 'application/json'])->assertCreated();
        $pieces = collect(inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$n2->id), ['file' => bkPdf(), 'fiscal_year' => 2023], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.pieces'))->keyBy('type.code');

        expect($pieces['financial_statements_n1'])->toMatchArray(['status' => 'available', 'fiscal_year' => 2025])
            ->and($pieces['financial_statements_n2'])->toMatchArray(['status' => 'expired', 'fiscal_year' => 2023]);
    });

    it('RG-BNK-02 · attestation d\'adhésion et fiche de conformité établies par la plateforme, jamais déposées', function () {
        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.bkType('membership_certificate')->id), ['file' => bkPdf()], ['Accept' => 'application/json'])
            ->assertConflict()->assertJsonPath('code', 'banking_piece_automatic');

        $pieces = collect(inSpace($this->manager)->getJson(bkUrl($this->member))->json('data.pieces'))->keyBy('type.code');
        expect($pieces['membership_certificate'])->toMatchArray(['status' => 'missing', 'source' => 'automatic'])
            ->and($pieces['compliance_sheet']['status'])->toBe('missing');

        GeneratedDocument::factory()->create([
            'member_id' => $this->member->id, 'type' => DocumentType::MembershipCertificate, 'status' => DocumentStatus::Valid,
            'fiscal_year' => 2026, 'valid_until' => '2027-01-31', 'issued_at' => '2026-02-01 09:00:00',
        ]);
        BankingScore::factory()->create(['member_id' => $this->member->id, 'compliance_level' => ComplianceLevel::Partial, 'computed_at' => '2026-11-20 09:00:00']);

        $pieces = collect(inSpace($this->manager)->getJson(bkUrl($this->member))->json('data.pieces'))->keyBy('type.code');
        expect($pieces['membership_certificate'])->toMatchArray(['status' => 'available', 'expires_at' => '2027-01-31', 'fiscal_year' => 2026])
            ->and($pieces['compliance_sheet'])->toMatchArray(['status' => 'available', 'issued_on' => '2026-11-20']);

        $this->travelTo('2027-02-01 08:00:00');
        // Deux mois plus tard, la session de test a expiré par inactivité : elle est rouverte.
        $this->flushSession();
        $pieces = collect(inSpace($this->manager)->getJson(bkUrl($this->member))->json('data.pieces'))->keyBy('type.code');
        expect($pieces['membership_certificate']['status'])->toBe('expired');
    });

    it('RG-BNK-03 · une pièce retirée du paramétrage ne se dépose plus et sort de la liste', function () {
        $type = bkType('bank_statements_6m');
        $type->active = false;
        $type->save();

        inSpace($this->manager)->post(bkUrl($this->member, '/pieces/'.$type->id), ['file' => bkPdf()], ['Accept' => 'application/json'])
            ->assertConflict()->assertJsonPath('code', 'banking_piece_inactive');
        expect(collect(inSpace($this->manager)->getJson(bkUrl($this->member))->json('data.pieces'))->pluck('type.code'))->not->toContain('bank_statements_6m')->toHaveCount(12);
    });

    it('RG-BNK-02 · état du dossier : incomplet, pièces expirées, complet ; une pièce facultative ne compte pas', function () {
        $dossier = app(BankingDossier::class);
        $read = fn (): array => Tenancy::bypass(fn (): array => $dossier->pieces($this->member->fresh()), 'Test.');
        expect($dossier->status($read()))->toBe(DossierStatus::Incomplete);

        foreach (BankingPieceType::query()->whereNull('automatic_source')->get() as $type) {
            BankingPiece::factory()->create([
                'member_id' => $this->member->id, 'piece_type_id' => $type->id, 'source' => 'automatic',
                'issued_on' => $type->validity_months === null ? null : '2026-11-01',
                'expires_at' => $type->validity_months === null ? null : '2027-02-01',
                'fiscal_year' => $type->vintage_offset === null ? null : 2026 - $type->vintage_offset,
            ]);
        }
        GeneratedDocument::factory()->create(['member_id' => $this->member->id, 'type' => DocumentType::MembershipCertificate, 'status' => DocumentStatus::Valid, 'fiscal_year' => 2026, 'valid_until' => '2027-01-31']);
        expect($dossier->status($read()))->toBe(DossierStatus::Incomplete);

        BankingScore::factory()->create(['member_id' => $this->member->id]);
        expect($dossier->status($read()))->toBe(DossierStatus::Complete);

        $this->travelTo('2027-02-15 08:00:00');
        expect($dossier->status($read()))->toBe(DossierStatus::Expired);

        $tax = bkType('tax_regularity');
        $tax->mandatory = false;
        $tax->save();
        $cnps = bkType('cnps_certificate');
        $cnps->mandatory = false;
        $cnps->save();
        $certificate = bkType('membership_certificate');
        $certificate->mandatory = false;
        $certificate->save();
        expect($dossier->status($read()))->toBe(DossierStatus::Expired);
        BankingPiece::query()->withoutGlobalScopes()->where('member_id', $this->member->id)->update(['fiscal_year' => 2026]);
        expect($dossier->status($read()))->toBe(DossierStatus::Complete)
            ->and($dossier->expiresAt($tax, null))->toBeNull()
            ->and($dossier->expiresAt($tax, CarbonImmutable::parse('2026-11-30'))?->toDateString())->toBe('2027-02-28');
    });
});

describe('droits et cloisonnement', function () {
    it('réservé à banking.manage : refusé (403) au chargé de facturation, au secrétariat, au formateur', function (Role $role) {
        bkConsent($this->member);

        inSpace(bkAgent($this->cga, $role))->getJson(bkUrl($this->member))->assertForbidden();
        inSpace(bkAgent($this->cga, $role))->post(bkUrl($this->member, '/pieces/'.bkType('rccm_statutes')->id), ['file' => bkPdf()], ['Accept' => 'application/json'])->assertForbidden();
        inSpace(bkAgent($this->cga, $role))->deleteJson(bkUrl($this->member, '/consent'))->assertForbidden();
    })->with([Role::CgaBillingOfficer, Role::CgaSecretary, Role::CgaTrainer]);

    it('ouvert à l\'expert-comptable et aux comptables', function (Role $role) {
        inSpace(bkAgent($this->cga, $role))->getJson(bkUrl($this->member))->assertOk();
    })->with([Role::CgaAccountantExpert, Role::CgaAccountant, Role::CgaLegal, Role::CgaTaxAdvisor]);

    it('RG-SEC-02 · un dossier d\'un autre CGA n\'existe pas (404), même avec la bancabilité activée', function () {
        $other = bkMember(bkCentre());
        bkConsent($other);

        inSpace($this->manager)->getJson(bkUrl($other))->assertNotFound();
        inSpace($this->manager)->post(bkUrl($other, '/pieces/'.bkType('rccm_statutes')->id), ['file' => bkPdf()], ['Accept' => 'application/json'])->assertNotFound();
        inSpace($this->manager)->deleteJson(bkUrl($other, '/consent'))->assertNotFound();
    });

    it('un adhérent n\'accède pas au dossier par les routes du CGA (403), le CNCGA non plus', function () {
        $owner = Membership::factory()->role(Role::MemberOwner)->create(['organization_id' => $this->cga->id, 'member_id' => $this->member->id]);

        inSpace($owner)->getJson(bkUrl($this->member))->assertForbidden();
        inSpace(Membership::factory()->role(Role::CncgaPresident)->create())->getJson(bkUrl($this->member))->assertNotFound();
    });
});
