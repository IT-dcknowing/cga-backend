<?php

namespace Database\Seeders;

use App\Domain\Banking\Models\BankingPieceType;
use Illuminate\Database\Seeder;

/**
 * Les 13 pièces du dossier bancaire (PRD F-BNK-02, 05-BACKEND-SCHEMA §15) : toutes obligatoires par défaut,
 * attestations de régularité fiscale et CNPS valables 3 mois (RG-BNK-02), états financiers suivis par millésime
 * (N-1, N-2), attestation d'adhésion et fiche de conformité établies par la plateforme. Liste paramétrable par
 * le CNCGA (RG-BNK-03) : une pièce déjà présente n'est jamais modifiée par le seeder.
 */
class BankingPieceTypeSeeder extends Seeder
{
    /**
     * code => [libellé, catégorie, validité en mois, millésime, source automatique]
     *
     * @var array<string, array{0: string, 1: string, 2: int|null, 3: int|null, 4: string|null}>
     */
    private const PIECES = [
        'rccm_statutes' => ['RCCM et statuts', 'legal', null, null, null],
        'tax_existence' => ['Déclaration fiscale d\'existence (NCC, IDU)', 'legal', null, null, null],
        'membership_certificate' => ['Attestation d\'adhésion de l\'exercice', 'membership', null, null, 'membership_certificate'],
        'financial_statements_n1' => ['États financiers N-1 visés', 'accounting', null, 1, null],
        'financial_statements_n2' => ['États financiers N-2 visés', 'accounting', null, 2, null],
        'gudef_filing' => ['Attestation de dépôt GUDEF', 'accounting', null, null, null],
        'tax_regularity' => ['Attestation de régularité fiscale', 'compliance', 3, null, null],
        'cnps_certificate' => ['Attestation CNPS', 'compliance', 3, null, null],
        'compliance_sheet' => ['Fiche de conformité (niveau déclaré par le CGA)', 'compliance', null, null, 'compliance'],
        'monthly_revenue_12m' => ['CA mensualisé 12 mois', 'financial', null, null, null],
        'operating_forecast' => ['Compte d\'exploitation prévisionnel', 'financial', null, null, null],
        'cash_flow_plan' => ['Plan de trésorerie prévisionnel', 'financial', null, null, null],
        'bank_statements_6m' => ['Relevés bancaires 6 mois', 'banking', null, null, null],
    ];

    public function run(): void
    {
        $order = 0;
        foreach (self::PIECES as $code => [$label, $category, $validity, $vintage, $automatic]) {
            $order += 10;
            if (BankingPieceType::query()->where('code', $code)->exists()) {
                continue;
            }
            $type = new BankingPieceType;
            $type->code = $code;
            $type->label = $label;
            $type->category = $category;
            $type->mandatory = true;
            $type->validity_months = $validity;
            $type->vintage_offset = $vintage;
            $type->automatic_source = $automatic;
            $type->active = true;
            $type->sort_order = $order;
            $type->save();
        }
    }
}
