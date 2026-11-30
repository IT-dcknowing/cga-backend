<?php

use App\Domain\Banking\Enums\BankAgreementStatus;
use App\Domain\Banking\Enums\BankingPieceStatus;
use App\Domain\Banking\Enums\BankOpinion;
use App\Domain\Banking\Enums\ComplianceLevel;
use App\Domain\Banking\Enums\ConsentMethod;
use App\Domain\Banking\Enums\FinancingStatus;
use App\Domain\Banking\Enums\Grade;
use App\Domain\Banking\Enums\PieceSource;
use App\Domain\Documents\Enums\DocumentType;
use App\Support\Database\Constraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Bancabilité (05-BACKEND-SCHEMA §15, PRD M18, étape 10.1, décision 0022) :
 * - banking_consents : consentement de l'adhérent (RG-BNK-01), en ligne par l'accès principal ou recueilli par
 *   écrit par le CGA (pièce obligatoire), avec le texte accepté ; retrait possible ;
 * - banking_piece_types : liste des pièces, paramétrable par le CNCGA (RG-BNK-03) ; millésime des états financiers
 *   (vintage_offset : 1 pour N-1, 2 pour N-2) ;
 * - banking_pieces : pièces déposées d'un dossier, avec leur date ou leur exercice et leur expiration (RG-BNK-02) ;
 * - banking_scores : scores historisés avec le paramétrage utilisé (RG-BNK-04) ;
 * - banks : banques sous convention réseau (organization_id nul) ou partenaires locaux d'un CGA ;
 * - financing_requests : demandes de financement et leur suivi (F-BNK-05).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banking_consents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations');
            $table->foreignUlid('member_id')->constrained('members');
            $table->string('method', 20);
            $table->foreignUlid('given_by_user_id')->nullable()->constrained('users');
            $table->foreignUlid('recorded_by_user_id')->constrained('users');
            $table->foreignUlid('proof_file_id')->nullable()->constrained('files');
            $table->text('consent_text');
            $table->char('consent_text_sha256', 64);
            $table->timestampTz('given_at');
            $table->timestampTz('withdrawn_at')->nullable();
            $table->foreignUlid('withdrawn_by_user_id')->nullable()->constrained('users');
            $table->timestampsTz();
            $table->index(['organization_id', 'member_id', 'given_at']);
        });
        Constraints::enum('banking_consents', 'method', ConsentMethod::class);
        // En ligne : l'adhérent lui-même ; par écrit : l'accord signé déposé par le CGA (RG-BNK-01).
        Constraints::check('banking_consents', 'banking_consents_proof', "(method = 'online' AND given_by_user_id IS NOT NULL) OR (method = 'written' AND proof_file_id IS NOT NULL)");
        Constraints::check('banking_consents', 'banking_consents_withdrawal', '(withdrawn_at IS NULL) = (withdrawn_by_user_id IS NULL)');
        // Un seul consentement en cours par dossier.
        DB::statement('CREATE UNIQUE INDEX banking_consents_active ON banking_consents (member_id) WHERE withdrawn_at IS NULL');

        Schema::create('banking_piece_types', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('label', 200);
            $table->string('category', 40);
            $table->boolean('mandatory')->default(true);
            $table->smallInteger('validity_months')->nullable();
            $table->smallInteger('vintage_offset')->nullable();
            $table->string('automatic_source', 30)->nullable();
            $table->boolean('active')->default(true);
            $table->smallInteger('sort_order')->default(0);
            $table->timestampsTz();
        });
        Constraints::in('banking_piece_types', 'automatic_source', ['membership_certificate', 'compliance']);
        Constraints::check('banking_piece_types', 'banking_piece_types_validity', '(validity_months IS NULL OR validity_months > 0) AND (vintage_offset IS NULL OR vintage_offset > 0) AND NOT (validity_months IS NOT NULL AND vintage_offset IS NOT NULL)');

        Schema::create('banking_pieces', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations');
            $table->foreignUlid('member_id')->constrained('members');
            $table->foreignUlid('piece_type_id')->constrained('banking_piece_types');
            $table->foreignUlid('file_id')->nullable()->constrained('files');
            $table->string('source', 20);
            $table->string('status', 20);
            $table->date('issued_on')->nullable();
            $table->smallInteger('fiscal_year')->nullable();
            $table->date('expires_at')->nullable();
            $table->foreignUlid('uploaded_by')->nullable()->constrained('users');
            $table->timestampsTz();
            $table->unique(['member_id', 'piece_type_id']);
            $table->index(['organization_id', 'member_id']);
        });
        Constraints::enum('banking_pieces', 'source', PieceSource::class);
        Constraints::enum('banking_pieces', 'status', BankingPieceStatus::class);
        Constraints::check('banking_pieces', 'banking_pieces_file', "source <> 'upload' OR file_id IS NOT NULL");

        Schema::create('banking_scores', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations');
            $table->foreignUlid('member_id')->constrained('members');
            $table->smallInteger('score');
            $table->char('grade', 1);
            $table->jsonb('details');
            $table->string('bank_opinion', 20)->nullable();
            $table->string('compliance_level', 20);
            $table->foreignUlid('computed_by')->nullable()->constrained('users');
            $table->timestampTz('computed_at');
            $table->index(['organization_id', 'member_id', 'computed_at']);
        });
        Constraints::enum('banking_scores', 'grade', Grade::class);
        Constraints::enum('banking_scores', 'bank_opinion', BankOpinion::class);
        Constraints::enum('banking_scores', 'compliance_level', ComplianceLevel::class);
        Constraints::check('banking_scores', 'banking_scores_range', 'score BETWEEN 0 AND 100');

        Schema::create('banks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations');
            $table->string('name', 150);
            $table->string('agreement_status', 20);
            $table->text('offers')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampsTz();
            $table->index(['organization_id', 'active']);
        });
        Constraints::enum('banks', 'agreement_status', BankAgreementStatus::class);

        Schema::create('financing_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations');
            $table->foreignUlid('member_id')->constrained('members');
            $table->foreignUlid('bank_id')->constrained('banks');
            $table->string('purpose', 255);
            $table->bigInteger('amount');
            $table->date('requested_on');
            $table->string('status', 20);
            $table->text('decision_reason')->nullable();
            $table->foreignUlid('file_document_id')->nullable()->constrained('generated_documents');
            $table->foreignUlid('created_by')->constrained('users');
            $table->timestampsTz();
            $table->index(['organization_id', 'member_id', 'status']);
        });
        Constraints::enum('financing_requests', 'status', FinancingStatus::class);
        Constraints::check('financing_requests', 'financing_requests_amount', 'amount > 0');

        // Le dossier bancaire PDF (F-BNK-06) est un document de la chaîne documentaire : type déjà déclaré.
        DB::statement('ALTER TABLE generated_documents DROP CONSTRAINT IF EXISTS generated_documents_type_check');
        DB::statement('ALTER TABLE document_templates DROP CONSTRAINT IF EXISTS document_templates_type_check');
        $types = array_map(static fn (DocumentType $type): string => $type->value, DocumentType::cases());
        Constraints::in('generated_documents', 'type', $types);
        Constraints::in('document_templates', 'type', array_values(array_diff($types, [DocumentType::Uploaded->value])));
    }

    public function down(): void
    {
        Schema::dropIfExists('financing_requests');
        Schema::dropIfExists('banks');
        Schema::dropIfExists('banking_scores');
        Schema::dropIfExists('banking_pieces');
        Schema::dropIfExists('banking_piece_types');
        Schema::dropIfExists('banking_consents');
    }
};
