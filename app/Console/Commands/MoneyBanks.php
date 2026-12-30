<?php

namespace App\Console\Commands;

use App\Services\BankSyncService;
use Illuminate\Console\Command;

/** Toutes les 15 minutes : opérations et soldes des banques reliées (Qonto, myPOS). */
class MoneyBanks extends Command
{
    protected $signature = 'app:argent-banques';

    protected $description = 'Met à jour les comptes reliés à Qonto et myPOS';

    public function handle(BankSyncService $banks): int
    {
        $result = $banks->run();
        $this->info($result['accounts'].' compte(s) à jour, '.$result['totals']['added'].' opération(s) ajoutée(s).');

        return self::SUCCESS;
    }
}
