<?php

namespace App\Support\Spreadsheets;

/**
 * Protection contre l'injection de formules dans les classeurs produits (02-TRD §6.7, A05) : une
 * valeur venue d'une saisie (raison sociale, objet d'une préoccupation, cellule importée…) qui commence
 * par = + - @, une tabulation ou un retour chariot reçoit le préfixe « ' » ; Excel et LibreOffice la
 * gardent alors comme texte, même si l'utilisateur modifie la cellule ou la copie dans un CSV.
 *
 * Un nombre ou un téléphone normalisé (« +2250707070707 », « -1500 ») ne peut porter aucune formule :
 * il reste tel quel (décision 0020). Les formules écrites par le serveur (totaux « =SUM(…) ») ne passent
 * pas par cette classe.
 */
final class FormulaGuard
{
    /** Premiers caractères qui font lire une cellule comme une formule. */
    private const TRIGGERS = ['=', '+', '-', '@', "\t", "\r"];

    /** Nombre ou téléphone : signe facultatif, chiffres, espaces et séparateurs décimaux seulement. */
    private const PLAIN_NUMBER = '/^[+-]?\d[\d\s.,]*$/';

    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || ! in_array($value[0], self::TRIGGERS, true)) {
            return $value;
        }

        return preg_match(self::PLAIN_NUMBER, $value) === 1 ? $value : "'".$value;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function row(array $values): array
    {
        return array_map(self::cell(...), $values);
    }
}
