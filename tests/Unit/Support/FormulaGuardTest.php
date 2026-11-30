<?php

use App\Support\Spreadsheets\FormulaGuard;

/*
 * Injection de formules dans les classeurs (02-TRD §6.7, A05 ; décision 0020) : préfixe « ' » devant une
 * saisie qui commence par = + - @, une tabulation ou un retour chariot ; nombres et téléphones intacts.
 */

it('02-TRD §6.7 A05 : neutralise une saisie qui commence par = + - @, tabulation ou retour chariot', function (string $value) {
    expect(FormulaGuard::cell($value))->toBe("'".$value);
})->with([
    'égal' => '=HYPERLINK("http://pirate.example","Cliquer")',
    'plus' => '+1+cmd|\' /C calc\'!A0',
    'moins' => '-2+3+cmd|\' /C calc\'!A0',
    'arobase' => '@SUM(1+1)',
    'tabulation' => "\t=1+1",
    'retour chariot' => "\r=1+1",
]);

it('garde tels quels les textes ordinaires, nombres, téléphones et valeurs non textuelles', function (mixed $value) {
    expect(FormulaGuard::cell($value))->toBe($value);
})->with([
    'texte' => 'ALPHA TEE',
    'vide' => '',
    'téléphone' => '+2250707070707',
    'négatif' => '-1500',
    'décimal' => '-12,5',
    'entier' => 42,
    'null' => null,
]);

it('protège chaque cellule d\'une ligne', function () {
    expect(FormulaGuard::row(['=1+1', 'ALPHA', 3]))->toBe(["'=1+1", 'ALPHA', 3]);
});
