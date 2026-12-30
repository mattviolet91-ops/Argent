<?php

namespace App\Support;

use Illuminate\Support\Str;

/** Mots des relevés bancaires : sens d'une opération d'après son libellé, mois en lettres. */
final class StatementWords
{
    /** Mots d'un libellé qui disent que l'argent arrive (quand rien d'autre ne le dit). */
    private const CREDIT = [
        'vir sepa recu', 'virement recu', 'vir recu', 'vir inst recu', 'vir inst re', 'virement de', 'vir de ', 'remise', 'versement',
        'avoir', 'rembt', 'remboursement', 'prime', 'interets', 'depot', 'salaire', 'paie ', 'allocation', 'caf ', 'encaissement',
        'en votre faveur', 'recu de',
    ];

    /** 1 si le libellé dit que l'argent arrive (« VIR SEPA RECU », « REMISE »…), −1 sinon. */
    public static function sign(string $label): int
    {
        return Str::contains(' '.Str::of($label)->ascii()->lower()->value().' ', self::CREDIT) ? 1 : -1;
    }

    /** « oct. », « OCTOBRE », « Aug » → 10, 10, 8 ; 0 si ce n'est pas un mois. */
    public static function month(string $name): int
    {
        $name = Str::of($name)->ascii()->lower()->rtrim('.')->value();
        if (str_starts_with($name, 'jui')) {
            return str_starts_with($name, 'juil') ? 7 : 6;
        }

        return ['jan' => 1, 'fev' => 2, 'feb' => 2, 'mar' => 3, 'avr' => 4, 'apr' => 4, 'mai' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7,
            'aou' => 8, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12][substr($name, 0, 3)] ?? 0;
    }
}
