<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\MoneyAccount;
use App\Models\MoneyAttachment;
use App\Models\MoneyPurchase;
use App\Models\MoneyTransaction;
use App\Models\MoneyWidgetKey;
use App\Models\WebauthnCredential;
use App\Services\ActivityLogger;
use App\Services\BackupService;
use App\Services\DevisClient;
use App\Services\MoneyAlertService;
use App\Services\MoneyLockService;
use App\Services\MoneySyncService;
use App\Services\PushService;
use App\Services\ResetService;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Réglages : lien avec l'app de devis, sécurité (code, mot de passe, journal), notifications, sauvegardes, export. */
class SettingsController extends Controller
{
    public function __construct(private readonly Settings $settings, private readonly MoneyLockService $lock) {}

    public function edit(MoneySyncService $sync, DevisClient $devis, PushService $push, BackupService $backups): View
    {
        $last = $this->settings->get('argent.last_sync_at');

        return view('settings', [
            'devisUrl' => $devis->url() ?: 'https://test.matts-couverture.fr',
            'devisLinked' => $devis->isConfigured(),
            'devisError' => $this->settings->get('devis.last_error'),
            'pushKey' => $push->publicKey(),
            'backups' => $backups->list()->take(10),
            'journal' => ActivityLog::query()->latest('id')->limit(15)->get(),
            'faceIdDevices' => WebauthnCredential::query()->where('user_id', auth()->id())->latest('id')->get(),
            'widgets' => MoneyWidgetKey::query()->latest('id')->get(),
            'accounts' => MoneyAccount::query()->active()->ordered()->get(),
            'syncAccount' => $sync->account(),
            'cashAccount' => $sync->cashAccount(),
            'lastSync' => $last ? Carbon::parse($last) : null,
            'lastResult' => (array) $this->settings->get('argent.last_sync', []),
            'lockMinutes' => $this->lock->lockMinutes(),
            'weeklyPush' => (bool) $this->settings->get('argent.weekly_push', true),
            'pushAmounts' => (bool) $this->settings->get('argent.push_amounts', false),
            'alertsEnabled' => (bool) $this->settings->get('alerts.enabled', true),
            'lockOnLeave' => $this->lock->locksOnLeave(),
            'alertsBudgetWarning' => (bool) $this->settings->get('alerts.budget_warning', true),
            'alertsReminders' => (bool) $this->settings->get('alerts.reminders', true),
            'alertsIncome' => (bool) $this->settings->get('alerts.income', true),
            'resetCounts' => [
                'comptes' => MoneyAccount::query()->count(),
                'mouvements' => MoneyTransaction::query()->count(),
                'justificatifs et factures' => MoneyAttachment::query()->count() + MoneyPurchase::query()->whereNotNull('file_path')->count(),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'lock_minutes' => ['required', 'integer', Rule::in(array_keys(MoneyLockService::DELAYS))],
            'sync_account_id' => ['nullable', 'integer', Rule::exists('money_accounts', 'id')],
            'cash_account_id' => ['nullable', 'integer', Rule::exists('money_accounts', 'id')],
        ], [], ['sync_account_id' => 'compte']);

        $this->settings->set([
            'argent.lock_minutes' => (int) $request->input('lock_minutes'),
            'argent.sync_account_id' => $request->integer('sync_account_id') ?: null,
            'argent.cash_account_id' => $request->integer('cash_account_id') ?: null,
            'argent.weekly_push' => $request->boolean('weekly_push'),
            'argent.push_amounts' => $request->boolean('push_amounts'),
            'alerts.enabled' => $request->boolean('alerts_enabled'),
            'argent.lock_on_leave' => $request->boolean('lock_on_leave'),
            'alerts.budget_warning' => $request->boolean('alerts_budget_warning'),
            'alerts.reminders' => $request->boolean('alerts_reminders'),
            'alerts.income' => $request->boolean('alerts_income'),
        ]);
        $this->lock->unlock($request);

        return redirect()->route('settings')->with('status', 'Réglages enregistrés.');
    }

    /** Adresse de l'app de devis et clé « App Argent » (gardée chiffrée), puis première mise à jour. */
    public function updateDevis(Request $request, DevisClient $devis, MoneySyncService $sync): RedirectResponse
    {
        $request->validate([
            'devis_url' => ['required', 'url:https', 'max:200'],
            'devis_token' => ['nullable', 'string', 'max:200'],
        ], ['devis_url.url' => 'Adresse invalide (ex. https://test.matts-couverture.fr).'], ['devis_url' => 'adresse']);
        $devis->configure((string) $request->input('devis_url'), trim((string) $request->input('devis_token', '')) ?: null);
        ActivityLogger::log('devis.link', 'Lien avec l\'app de devis enregistré');

        try {
            $result = $sync->run();
        } catch (\RuntimeException $e) {
            return redirect()->route('settings')->withErrors(['devis_token' => $e->getMessage()]);
        }
        $this->settings->set(['devis.last_error' => null]);

        return redirect()->route('settings')->with('status', $result === null
            ? 'Enregistré. Choisissez aussi le compte qui reçoit les paiements (ci-dessous).'
            : 'Relié à l\'app de devis : '.$result['added'].' ajouté(s), '.$result['updated'].' modifié(s), '.$result['removed'].' retiré(s).');
    }

    /** Mot de passe de connexion (le code Argent reste à part). */
    public function updatePassword(Request $request): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()],
        ], ['current_password.current_password' => 'Mot de passe actuel incorrect.']);
        $user = $request->user();
        $user->forceFill(['password' => Hash::make((string) $request->input('password'))])->save();
        // Les autres appareils connectés sont déconnectés.
        auth()->logoutOtherDevices((string) $request->input('password'));
        ActivityLogger::log('auth.password', 'Mot de passe changé');

        return redirect()->route('settings')->with('status', 'Mot de passe changé. Les autres appareils sont déconnectés.');
    }

    /** Une sauvegarde de la base (fichier à garder chez soi). */
    public function backup(string $name): BinaryFileResponse
    {
        $path = BackupService::DIR.'/'.basename($name);
        abort_unless(Storage::disk('local')->exists($path), 404);
        ActivityLogger::log('backup.download', 'Sauvegarde téléchargée');

        return response()->download(Storage::disk('local')->path($path), $name, ['Cache-Control' => 'no-store']);
    }

    public function updateCode(Request $request): RedirectResponse
    {
        $request->validate([
            'current_code' => ['required', 'string'],
            'code' => ['required', 'string', 'regex:/^\d{4,8}$/', 'confirmed'],
        ], [
            'current_code.required' => 'Tapez le code actuel.',
            'code.regex' => 'Le code doit faire de 4 à 8 chiffres.',
            'code.confirmed' => 'Les deux codes ne sont pas identiques.',
        ]);
        if (! $this->lock->checkCode((string) $request->input('current_code'))) {
            $this->lock->failed($request);
            throw ValidationException::withMessages(['current_code' => 'Code actuel incorrect.']);
        }

        $this->lock->setCode($request->user(), (string) $request->input('code'));
        $this->lock->unlock($request);
        ActivityLogger::log('argent.code', 'Code Argent changé');

        return redirect()->route('settings')->with('status', 'Nouveau code Argent enregistré.');
    }

    /** Remise à zéro : code Argent exigé, sauvegarde faite juste avant. */
    public function reset(Request $request, ResetService $reset): RedirectResponse
    {
        $refuse = fn (string $message) => throw ValidationException::withMessages(['reset_code' => $message])->redirectTo(route('settings').'#remise-a-zero');
        if ($wait = $this->lock->blockedFor()) {
            $refuse('Trop de codes faux. Réessayez dans '.max(1, (int) ceil($wait / 60)).' minute(s).');
        }
        if (! $this->lock->checkCode((string) $request->string('reset_code'))) {
            $left = $this->lock->failed($request);
            $refuse('Code faux : rien n\'a été effacé.'.($left > 0 ? ' Encore '.$left.' essai(s).' : ''));
        }
        $this->lock->succeeded();

        $count = MoneyTransaction::query()->count();
        try {
            $reset->run($request->boolean('reset_keep_devis'));
        } catch (\Throwable $e) {
            report($e);
            $refuse('La remise à zéro n\'a pas pu se faire. Réessayez plus tard.');
        }
        ActivityLogger::log('argent.reset', 'App remise à zéro ('.$count.' mouvement(s) effacé(s), sauvegarde faite avant)');

        return redirect()->route('accounts.index')->with('offline_refresh', true)
            ->with('status', 'L\'app repart de zéro. Indiquez ce que vous avez aujourd\'hui sur chaque compte, puis importez vos relevés.');
    }

    /** « Mettre à jour maintenant » : paiements et frais des devis, dépenses fixes. */
    public function sync(Request $request, MoneySyncService $sync): RedirectResponse
    {
        $fixed = $sync->runRecurring();
        try {
            $result = $sync->run();
        } catch (\RuntimeException $e) {
            return back()->withErrors(['sync' => $e->getMessage()]);
        }
        if ($result === null) {
            return back()->withErrors(['sync' => 'Reliez d\'abord l\'app de devis et choisissez le compte qui reçoit les paiements (Réglages).']);
        }
        $this->settings->set(['devis.last_error' => null]);
        app(MoneyAlertService::class)->check();

        return back()->with('status', 'À jour : '.$result['added'].' ajouté(s), '.$result['updated'].' modifié(s), '.$result['removed'].' retiré(s)'
            .($fixed ? ', '.$fixed.' dépense(s) fixe(s)' : '').'.');
    }

    /** Texte sûr pour Excel : pas d'exécution de formule (libellés venant de la banque ou des clients). */
    private static function csvText(?string $value): ?string
    {
        return $value !== null && preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    /** Tous les mouvements en CSV (ouvrable dans Excel) : une copie à garder. */
    public function export(): StreamedResponse
    {
        ActivityLogger::log('argent.export', 'Export des mouvements de l\'app Argent');

        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Date', 'Compte', 'Perso/Pro', 'Catégorie', 'Libellé', 'Montant', 'Type', 'Origine', 'Note'], ';', '"', '');
            foreach (MoneyTransaction::query()->with(['account', 'category'])->orderBy('occurred_on')->orderBy('id')->lazy(500) as $t) {
                fputcsv($out, [
                    $t->occurred_on->format('d/m/Y'),
                    self::csvText($t->account?->name),
                    $t->account?->scopeLabel(),
                    self::csvText($t->category?->name),
                    self::csvText($t->label),
                    number_format($t->amount / 100, 2, ',', ''),
                    match ($t->kind) {
                        'transfer' => 'Virement', 'income' => 'Entrée', default => 'Sortie'
                    },
                    MoneyTransaction::SOURCES[$t->source] ?? $t->source,
                    self::csvText($t->notes),
                ], ';', '"', '');
            }
            fclose($out);
        }, 'argent-'.today()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
