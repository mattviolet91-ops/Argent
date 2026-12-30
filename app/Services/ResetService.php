<?php

namespace App\Services;

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\PurchaseController;
use App\Models\MoneyAccount;
use App\Models\MoneyCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Remise à zéro : toutes les données d'argent sont effacées, l'app repart comme au premier
 * jour (deux comptes à 0 €, catégories de départ). Gardés : la connexion, le code, Face ID,
 * les notifications, les widgets, les réglages de sécurité et le journal.
 */
class ResetService
{
    /** Tables vidées, dans cet ordre (les lignes liées d'abord). */
    public const TABLES = [
        'money_bank_links',
        'money_tag_transaction', 'money_attachments', 'money_loan_entries', 'money_people', 'money_purchases',
        'money_credits', 'money_goals', 'money_rules', 'money_scope_rules', 'money_weekly_reports',
        'money_transactions', 'money_recurrings', 'money_tags', 'money_accounts', 'money_categories',
    ];

    /** Tables « money_ » gardées. */
    public const KEPT = ['money_widget_keys'];

    /** Dossiers privés vidés : justificatifs, factures, relevés en cours d'import. */
    private const FOLDERS = [AttachmentController::FOLDER, PurchaseController::FOLDER, ImportController::FOLDER];

    /** Réglages qui parlent des données effacées. */
    private const SETTINGS = [
        'advisor.', 'subscriptions.', 'imports.', 'banks.', 'alerts.sent',
        'argent.sync_account_id', 'argent.cash_account_id', 'argent.last_sync_at', 'argent.last_sync',
        'devis.summary', 'devis.last_error', 'devis.last_error_at',
    ];

    public function __construct(private readonly BackupService $backups, private readonly Settings $settings) {}

    /**
     * Sauvegarde, puis efface tout. $keepDevis : l'app de devis reste reliée (ses paiements et
     * frais reviendront à la prochaine mise à jour).
     *
     * @throws \RuntimeException sauvegarde impossible : rien n'est effacé
     */
    public function run(bool $keepDevis): void
    {
        $disk = Storage::disk('local');
        $backup = BackupService::DIR.'/'.$this->backups->create();
        if (! $disk->exists($backup) || $disk->size($backup) === 0) {
            throw new \RuntimeException('Sauvegarde vide.');
        }

        $pro = DB::transaction(function () {
            foreach (self::TABLES as $table) {
                DB::table($table)->delete();
            }
            MoneyCategory::createStarting();

            return MoneyAccount::createStarting();
        });

        $this->settings->forget([...self::SETTINGS, ...($keepDevis ? [] : ['devis.'])]);
        $this->settings->set(['argent.sync_account_id' => $pro->id]);
        foreach (self::FOLDERS as $folder) {
            $disk->deleteDirectory($folder);
        }
    }
}
