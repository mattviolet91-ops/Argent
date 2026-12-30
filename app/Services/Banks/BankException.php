<?php

namespace App\Services\Banks;

use RuntimeException;

/** Banque injoignable, clé refusée ou réponse inattendue. Le message, en français, s'affiche tel quel. */
class BankException extends RuntimeException
{
    /**
     * @param  bool  $refused  clé refusée : inutile de réessayer sans nouvelle clé
     * @param  string  $detail  détails techniques (jamais de montant, de clé ni de numéro de compte)
     */
    public function __construct(string $message, public readonly bool $refused = false, public readonly string $detail = '')
    {
        parent::__construct($message);
    }
}
