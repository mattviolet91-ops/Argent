<?php

namespace App\Services\Banks;

use RuntimeException;

/** Banque injoignable, clé refusée ou réponse inattendue. Le message, en français, s'affiche tel quel. */
class BankException extends RuntimeException
{
    /**
     * @param  bool  $refused  clé refusée : inutile de réessayer sans nouvelle clé
     * @param  string  $detail  détails techniques (jamais de montant, de clé ni de numéro de compte)
     * @param  string|null  $field  champ à corriger, parmi ceux de BankClient::fields()
     */
    public function __construct(string $message, public readonly bool $refused = false, public readonly string $detail = '', public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}
