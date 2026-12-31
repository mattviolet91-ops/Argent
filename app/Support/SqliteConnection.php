<?php

namespace App\Support;

use Illuminate\Database\SQLiteConnection as BaseConnection;
use PDOException;
use Throwable;

/**
 * Réserve l'écriture dès le début d'une transaction.
 *
 * Par défaut, SQLite ne la réserve qu'à la première écriture : si une autre page (ou une tâche automatique)
 * a écrit entre-temps, il refuse aussitôt (« database is locked »), sans attendre busy_timeout.
 * Réservée au début, chacun attend son tour. Les lectures ne sont jamais bloquées (WAL).
 */
class SqliteConnection extends BaseConnection
{
    protected function executeBeginTransactionStatement()
    {
        parent::executeBeginTransactionStatement();

        // PHP 8.4 et plus : Laravel ouvre déjà la transaction avec « transaction_mode ».
        if (PHP_VERSION_ID >= 80400) {
            return;
        }

        $pdo = $this->getPdo();

        try {
            // N'efface rien (« where 0 ») : la commande sert seulement à prendre la place.
            $pdo->exec('delete from "migrations" where 0');
        } catch (Throwable $e) {
            // Toute première installation : la table n'existe pas encore, personne d'autre n'écrit.
            if ($e instanceof PDOException && str_contains($e->getMessage(), 'no such table')) {
                return;
            }

            $pdo->rollBack();

            throw $e;
        }
    }
}
