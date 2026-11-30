<?php

/*
|--------------------------------------------------------------------------
| Bancabilité (PRD M18, décision 0022)
|--------------------------------------------------------------------------
|
| Libellés des critères et sous-critères du score, des catégories de pièces
| et présentation des valeurs du dossier bancaire PDF.
|
*/

return [

    'criteria' => [
        'solvency' => 'Solvabilité / poids économique',
        'compliance' => 'Conformité',
        'diligence' => 'Assiduité / réactivité',
        'bank_opinion' => 'Avis bancaire',
    ],

    'sub' => [
        'revenue_band' => 'Niveau de chiffre d\'affaires',
        'tax_recovery' => 'Recouvrement des impôts dus sur 12 mois',
        'pieces' => 'Pièces du dossier disponibles et valides',
        'declared_level' => 'Niveau de conformité déclaré par le CGA',
        'on_time_filings' => 'Déclarations dans les délais sur 12 mois',
        'fees_up_to_date' => 'Honoraires à jour',
        'closing_pieces_on_time' => 'Pièces de clôture remises à temps',
    ],

    'categories' => [
        'legal' => 'Identité juridique',
        'membership' => 'Adhésion',
        'accounting' => 'Comptable',
        'compliance' => 'Conformité',
        'financial' => 'Financier',
        'banking' => 'Bancaire',
    ],

    'score_value' => ':score / 100',
    'no_opinion' => 'Sans avis',
    'piece_fiscal_year' => 'Exercice :year',
    'piece_expires' => 'Valable jusqu\'au :date',

];
