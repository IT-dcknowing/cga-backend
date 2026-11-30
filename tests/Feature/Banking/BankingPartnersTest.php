<?php

use App\Domain\Banking\Composers\BankingFileComposer;
use App\Domain\Banking\Enums\BankAgreementStatus;
use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Banking\Models\Bank;
use App\Domain\Banking\Models\BankingConsent;
use App\Domain\Banking\Models\BankingPieceType;
use App\Domain\Banking\Models\BankingScore;
use App\Domain\Banking\Models\FinancingRequest;
use App\Domain\Documents\Enums\DocumentStatus;
use App\Domain\Documents\Enums\DocumentType;
use App\Domain\Documents\Models\GeneratedDocument;
use App\Domain\Members\Models\Member;
use App\Domain\Organizations\Models\Organization;
use App\Domain\Users\Enums\Role;
use App\Domain\Users\Models\Membership;
use App\Support\Tenancy\Tenancy;
use Database\Seeders\BankingPieceTypeSeeder;
use Database\Seeders\TemplateSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Banques partenaires, demandes de financement, dossier PDF et paramétrage des pièces (06-IMPLEMENTATION-PLAN étape
 * 10.2, F-BNK-04 à 06 et 08, RG-BNK-03, 05, décision 0022).
 */

function bpRequestUrl(Member $member): string
{
    return "/api/v1/cga/members/{$member->id}/banking/requests";
}

beforeEach(function () {
    Storage::fake();
    $this->travelTo('2026-11-28 10:00:00');
    $this->cga = Organization::factory()->profileComplete()->create(['banking_enabled' => true]);
    $this->manager = Membership::factory()->role(Role::CgaManager)->create(['organization_id' => $this->cga->id]);
    $this->president = Membership::factory()->role(Role::CncgaPresident)->create();
    $this->member = Member::factory()->active()->create(['organization_id' => $this->cga->id]);
    BankingConsent::factory()->create(['member_id' => $this->member->id]);
    $this->networkBank = Bank::factory()->create(['name' => 'Banque Réseau']);
});

describe('banques partenaires (F-BNK-04)', function () {
    it('F-BNK-04 · le CGA voit les banques du réseau en lecture et ses partenaires locaux, jamais ceux d\'un autre CGA', function () {
        $local = Bank::factory()->create(['organization_id' => $this->cga->id, 'name' => 'Banque Locale', 'agreement_status' => BankAgreementStatus::Negotiating]);
        Bank::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Banque Ailleurs']);

        $banks = collect(inSpace($this->manager)->getJson('/api/v1/cga/banking/banks')->assertOk()->json('data'))->keyBy('name');

        expect($banks->keys()->all())->toBe(['Banque Réseau', 'Banque Locale'])
            ->and($banks['Banque Réseau'])->toMatchArray(['scope' => 'network', 'can' => ['update' => false]])
            ->and($banks['Banque Locale'])->toMatchArray(['scope' => 'local', 'agreement_status_label' => 'En négociation', 'can' => ['update' => true]]);
        expect($local->isNetwork())->toBeFalse();
    });

    it('F-BNK-04 · le CGA ajoute et modifie un partenaire local, rattaché à son centre par le serveur', function () {
        $created = inSpace($this->manager)->postJson('/api/v1/cga/banking/banks', [
            'name' => 'Banque Locale', 'agreement_status' => 'to_approach', 'offers' => 'Crédit de campagne', 'organization_id' => Organization::factory()->create()->id,
        ])->assertCreated()->assertJsonPath('data.scope', 'local')->assertJsonPath('data.active', true);
        $bank = Bank::query()->findOrFail($created->json('data.id'));
        expect($bank->organization_id)->toBe($this->cga->id);

        inSpace($this->manager)->putJson("/api/v1/cga/banking/banks/{$bank->id}", ['name' => 'Banque Locale SA', 'agreement_status' => 'signed', 'offers' => null, 'active' => false])
            ->assertOk()->assertJsonPath('data.name', 'Banque Locale SA')->assertJsonPath('data.active', false)->assertJsonPath('data.offers', null);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => $bank->getMorphClass(), 'subject_id' => $bank->id, 'event' => 'updated']);
    });

    it('F-BNK-04 · une banque du réseau ne se modifie pas depuis un CGA (403) ; une banque d\'un autre CGA n\'existe pas (404)', function () {
        $foreign = Bank::factory()->create(['organization_id' => Organization::factory()->create()->id]);
        $payload = ['name' => 'X', 'agreement_status' => 'signed', 'offers' => null, 'active' => true];

        inSpace($this->manager)->putJson("/api/v1/cga/banking/banks/{$this->networkBank->id}", $payload)->assertForbidden();
        inSpace($this->manager)->putJson("/api/v1/cga/banking/banks/{$foreign->id}", $payload)->assertNotFound();
        inSpace(Membership::factory()->role(Role::CgaSecretary)->create(['organization_id' => $this->cga->id]))->getJson('/api/v1/cga/banking/banks')->assertForbidden();
    });

    it('F-BNK-04 · 422 : nom, statut de convention, « actif » interdit à la création et exigé à la modification', function () {
        inSpace($this->manager)->postJson('/api/v1/cga/banking/banks', ['agreement_status' => 'peut-être', 'active' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'agreement_status', 'offers', 'active']);
        $local = Bank::factory()->create(['organization_id' => $this->cga->id]);
        inSpace($this->manager)->putJson("/api/v1/cga/banking/banks/{$local->id}", ['name' => 'Y', 'agreement_status' => 'signed', 'offers' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('active');
    });

    it('F-BNK-04 · le CNCGA gère les banques sous convention réseau ; les partenaires locaux ne lui sont pas montrés', function () {
        Bank::factory()->create(['organization_id' => $this->cga->id, 'name' => 'Banque Locale']);

        expect(collect(inSpace($this->president)->getJson('/api/v1/network/banking/banks')->assertOk()->json('data'))->pluck('name')->all())->toBe(['Banque Réseau']);
        $created = inSpace($this->president)->postJson('/api/v1/network/banking/banks', ['name' => 'Banque Convention', 'agreement_status' => 'signed', 'offers' => 'Ligne PME'])
            ->assertCreated()->assertJsonPath('data.scope', 'network')->assertJsonPath('data.can.update', true);
        expect(Bank::query()->findOrFail($created->json('data.id'))->organization_id)->toBeNull();
        inSpace($this->president)->putJson("/api/v1/network/banking/banks/{$this->networkBank->id}", ['name' => 'Banque Réseau', 'agreement_status' => 'negotiating', 'offers' => null, 'active' => true])
            ->assertOk()->assertJsonPath('data.agreement_status', 'negotiating');

        inSpace(Membership::factory()->role(Role::CncgaViewer)->create())->getJson('/api/v1/network/banking/banks')->assertForbidden();
        inSpace($this->manager)->postJson('/api/v1/network/banking/banks', ['name' => 'Z', 'agreement_status' => 'signed', 'offers' => null])->assertForbidden();
    });
});

describe('demandes de financement (F-BNK-05)', function () {
    it('F-BNK-05 · + Nouvelle demande : banque, objet, montant, date ; la demande naît « en préparation »', function () {
        inSpace($this->manager)->postJson(bpRequestUrl($this->member), ['bank_id' => $this->networkBank->id, 'purpose' => 'Fonds de roulement', 'amount' => 5_000_000, 'requested_on' => '2026-11-28', 'status' => 'granted'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'preparing')
            ->assertJsonPath('data.status_label', 'En préparation')
            ->assertJsonPath('data.bank.name', 'Banque Réseau')
            ->assertJsonPath('data.amount', 5_000_000);

        inSpace($this->manager)->getJson(bpRequestUrl($this->member))->assertOk()->assertJsonCount(1, 'data');
        $created = Tenancy::bypass(fn () => FinancingRequest::query()->sole(), 'Test.');
        expect($created->created_by)->toBe($this->manager->user_id);
    });

    it('F-BNK-05 · 422 : banque d\'un autre CGA ou inconnue, objet, montant positif, date ; 409 pour une banque désactivée', function () {
        $foreign = Bank::factory()->create(['organization_id' => Organization::factory()->create()->id]);

        inSpace($this->manager)->postJson(bpRequestUrl($this->member), ['bank_id' => $foreign->id, 'amount' => 0, 'requested_on' => '28/11/2026'])
            ->assertUnprocessable()->assertJsonValidationErrors(['bank_id', 'purpose', 'amount', 'requested_on']);
        $inactive = Bank::factory()->create(['organization_id' => $this->cga->id, 'active' => false]);
        inSpace($this->manager)->postJson(bpRequestUrl($this->member), ['bank_id' => $inactive->id, 'purpose' => 'Matériel', 'amount' => 1, 'requested_on' => '2026-11-28'])
            ->assertConflict()->assertJsonPath('code', 'banking_bank_inactive');
    });

    it('F-BNK-05 · changement de statut avec motif, tracé ; même statut refusé (409) ; motif exigé (422)', function () {
        $financing = FinancingRequest::factory()->create(['member_id' => $this->member->id, 'bank_id' => $this->networkBank->id]);

        inSpace($this->manager)->putJson("/api/v1/cga/banking/requests/{$financing->id}/status", ['status' => 'submitted', 'reason' => 'Déposée à l\'agence du Plateau'])
            ->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.decision_reason', 'Déposée à l\'agence du Plateau');
        inSpace($this->manager)->putJson("/api/v1/cga/banking/requests/{$financing->id}/status", ['status' => 'submitted', 'reason' => 'Encore'])
            ->assertConflict()->assertJsonPath('code', 'financing_status_unchanged');
        inSpace($this->manager)->putJson("/api/v1/cga/banking/requests/{$financing->id}/status", ['status' => 'granted'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        inSpace($this->manager)->putJson("/api/v1/cga/banking/requests/{$financing->id}/status", ['status' => 'rejected', 'reason' => 'Garanties insuffisantes'])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['subject_type' => $financing->getMorphClass(), 'subject_id' => $financing->id, 'event' => 'updated']);
        expect(Tenancy::bypass(fn () => $financing->fresh()?->status, 'Test.'))->toBe(FinancingStatus::Rejected);
    });

    it('RG-SEC-02 · une demande d\'un autre CGA n\'existe pas (404) ; dossier gelé : statut figé (409)', function () {
        $foreign = FinancingRequest::factory()->create();
        inSpace($this->manager)->putJson("/api/v1/cga/banking/requests/{$foreign->id}/status", ['status' => 'submitted', 'reason' => 'x'])->assertNotFound();

        $financing = FinancingRequest::factory()->create(['member_id' => $this->member->id, 'bank_id' => $this->networkBank->id]);
        inSpace($this->manager)->deleteJson("/api/v1/cga/members/{$this->member->id}/banking/consent")->assertOk();
        inSpace($this->manager)->putJson("/api/v1/cga/banking/requests/{$financing->id}/status", ['status' => 'submitted', 'reason' => 'x'])
            ->assertConflict()->assertJsonPath('code', 'banking_consent_required');
        inSpace(Membership::factory()->role(Role::CgaTrainer)->create(['organization_id' => $this->cga->id]))
            ->putJson("/api/v1/cga/banking/requests/{$financing->id}/status", ['status' => 'submitted', 'reason' => 'x'])->assertForbidden();
    });
});

describe('dossier PDF (F-BNK-06)', function () {
    beforeEach(function () {
        $this->seed(TemplateSeeder::class);
        $this->seed(BankingPieceTypeSeeder::class);
        config(['queue.default' => 'sync']);
        fakePdfConverter();
    });

    it('F-BNK-06 · score exigé (409) ; dossier produit par la chaîne documentaire avec son cachet, non montré à l\'adhérent', function () {
        $url = "/api/v1/cga/members/{$this->member->id}/banking/file";
        inSpace($this->manager)->postJson($url, [])->assertConflict()->assertJsonPath('code', 'banking_score_required');

        inSpace($this->manager)->postJson("/api/v1/cga/members/{$this->member->id}/banking/score", ['compliance_level' => 'compliant', 'bank_opinion' => 'favorable'])->assertCreated();
        $response = inSpace($this->manager)->postJson($url, [])->assertAccepted()->assertJsonPath('data.type', 'banking_file');

        $document = storedDocument((string) $response->json('data.id'));
        $score = Tenancy::bypass(fn () => BankingScore::query()->sole(), 'Test.');
        expect($document->type)->toBe(DocumentType::BankingFile)
            ->and($document->status)->toBe(DocumentStatus::Valid)
            ->and($document->visible_to_member)->toBeFalse()
            ->and($document->source_type)->toBe('banking_score')
            ->and($document->source_id)->toBe($score->id)
            ->and($document->verification_token)->not->toBeNull()
            ->and($document->pdf_file_id)->not->toBeNull();
    });

    it('F-BNK-06 · dossier produit pour une demande : banque, objet, montant au dossier, demande reliée au document', function () {
        $financing = FinancingRequest::factory()->create(['member_id' => $this->member->id, 'bank_id' => $this->networkBank->id, 'purpose' => 'Achat de matériel']);
        BankingScore::factory()->create(['member_id' => $this->member->id, 'computed_at' => '2026-11-27 09:00:00']);

        $response = inSpace($this->manager)->postJson("/api/v1/cga/members/{$this->member->id}/banking/file", ['financing_request_id' => $financing->id])->assertAccepted();

        $document = storedDocument((string) $response->json('data.id'));
        expect($document->source_type)->toBe('financing_request')
            ->and(Tenancy::bypass(fn () => $financing->fresh()?->file_document_id, 'Test.'))->toBe($document->id);

        $content = app(BankingFileComposer::class)->compose($document);
        expect($content->values)->toMatchArray(['request_bank' => 'Banque Réseau', 'request_purpose' => 'Achat de matériel', 'request_amount' => '5 000 000 FCFA', 'score_value' => '70 / 100', 'score_grade' => 'B', 'bank_opinion' => 'Sans avis'])
            ->and($content->values)->not->toHaveKey('member_portfolio')
            ->and($content->rows['piece_label'])->toHaveCount(13)
            ->and($content->rows['piece_label'][0])->toBe(['piece_label' => 'RCCM et statuts', 'piece_status' => 'Manquante', 'piece_date' => '—']);
    });

    it('F-BNK-06 · 422 pour une demande d\'un autre dossier ; 403 hors banking.manage', function () {
        $other = FinancingRequest::factory()->create(['member_id' => Member::factory()->active()->create(['organization_id' => $this->cga->id])->id, 'bank_id' => $this->networkBank->id]);
        BankingScore::factory()->create(['member_id' => $this->member->id]);

        inSpace($this->manager)->postJson("/api/v1/cga/members/{$this->member->id}/banking/file", ['financing_request_id' => $other->id])
            ->assertUnprocessable()->assertJsonValidationErrors('financing_request_id');
        inSpace(Membership::factory()->role(Role::CgaBillingOfficer)->create(['organization_id' => $this->cga->id]))
            ->postJson("/api/v1/cga/members/{$this->member->id}/banking/file", [])->assertForbidden();
        expect(GeneratedDocument::query()->withoutGlobalScopes()->where('type', DocumentType::BankingFile)->count())->toBe(0);
    });
});

describe('paramétrage des pièces (F-BNK-08, RG-BNK-03, RG-BNK-05)', function () {
    beforeEach(function () {
        $this->seed(BankingPieceTypeSeeder::class);
    });

    it('RG-BNK-03 · le CNCGA liste, ajoute, rend facultative, change la validité et désactive une pièce ; tracé', function () {
        inSpace($this->president)->getJson('/api/v1/network/banking/piece-types')->assertOk()->assertJsonCount(13, 'data')
            ->assertJsonPath('data.0.code', 'rccm_statutes')->assertJsonPath('data.0.category_label', 'Identité juridique')
            ->assertJsonPath('data.2.automatic', true);

        $created = inSpace($this->president)->postJson('/api/v1/network/banking/piece-types', ['label' => 'Attestation de domiciliation', 'category' => 'banking', 'mandatory' => false, 'validity_months' => 6, 'code' => 'pirate'])
            ->assertCreated()->assertJsonPath('data.code', 'attestation_de_domiciliation')->assertJsonPath('data.active', true)->assertJsonPath('data.automatic', false);
        inSpace($this->president)->postJson('/api/v1/network/banking/piece-types', ['label' => 'Attestation de domiciliation', 'category' => 'banking', 'mandatory' => true, 'validity_months' => null])
            ->assertCreated()->assertJsonPath('data.code', 'attestation_de_domiciliation_2');

        $cnps = BankingPieceType::query()->where('code', 'cnps_certificate')->sole();
        inSpace($this->president)->putJson("/api/v1/network/banking/piece-types/{$cnps->id}", ['label' => 'Attestation CNPS', 'category' => 'compliance', 'mandatory' => false, 'validity_months' => 6, 'active' => false, 'sort_order' => 5])
            ->assertOk()->assertJsonPath('data.validity_months', 6)->assertJsonPath('data.mandatory', false)->assertJsonPath('data.active', false)->assertJsonPath('data.sort_order', 5);
        $this->assertDatabaseHas('audit_logs', ['subject_type' => $cnps->getMorphClass(), 'subject_id' => $cnps->id, 'event' => 'updated', 'user_id' => $this->president->user_id]);

        // Une durée de validité remplace le millésime des états financiers (les deux ne vont pas ensemble).
        $n1 = BankingPieceType::query()->where('code', 'financial_statements_n1')->sole();
        inSpace($this->president)->putJson("/api/v1/network/banking/piece-types/{$n1->id}", ['label' => 'États financiers N-1 visés', 'category' => 'accounting', 'mandatory' => true, 'validity_months' => 12, 'active' => true])
            ->assertOk()->assertJsonPath('data.vintage_offset', null)->assertJsonPath('data.validity_months', 12);
        expect(BankingPieceType::query()->findOrFail($created->json('data.id'))->sort_order)->toBeGreaterThan(130);
    });

    it('RG-BNK-03 · 422 : libellé, catégorie hors liste, validité hors bornes, « active » exigée à la modification', function () {
        inSpace($this->president)->postJson('/api/v1/network/banking/piece-types', ['category' => 'divers', 'mandatory' => 'oui', 'validity_months' => 0, 'active' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['label', 'category', 'mandatory', 'validity_months', 'active']);
        $type = BankingPieceType::query()->where('code', 'rccm_statutes')->sole();
        inSpace($this->president)->putJson("/api/v1/network/banking/piece-types/{$type->id}", ['label' => 'RCCM', 'category' => 'legal', 'mandatory' => true, 'validity_months' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('active');
    });

    it('RG-BNK-04 · paramétrage commun au réseau : un CGA ou la consultation du CNCGA ne le modifient pas (403)', function () {
        $type = BankingPieceType::query()->where('code', 'rccm_statutes')->sole();
        $payload = ['label' => 'RCCM', 'category' => 'legal', 'mandatory' => false, 'validity_months' => null, 'active' => true];

        inSpace($this->manager)->getJson('/api/v1/network/banking/piece-types')->assertForbidden();
        inSpace($this->manager)->putJson("/api/v1/network/banking/piece-types/{$type->id}", $payload)->assertForbidden();
        inSpace(Membership::factory()->role(Role::CncgaViewer)->create())->putJson("/api/v1/network/banking/piece-types/{$type->id}", $payload)->assertForbidden();
        inSpace($this->president)->putJson('/api/v1/network/banking/piece-types/'.strtolower((string) Str::ulid()), $payload)->assertNotFound();
        expect($type->fresh()?->mandatory)->toBeTrue();
    });
});
