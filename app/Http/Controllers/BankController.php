<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsMoneyInput;
use App\Models\MoneyAccount;
use App\Models\MoneyBankLink;
use App\Services\ActivityLogger;
use App\Services\Banks\BankClient;
use App\Services\Banks\BankException;
use App\Services\BankSyncService;
use App\Services\MoneyAlertService;
use App\Services\MoneyStatsService;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Banques en direct : clés de Qonto et de myPOS, comptes suivis, portefeuille d'espèces. */
class BankController extends Controller
{
    use ReadsMoneyInput;

    /** Depuis quand reprendre les opérations, à la liaison : clé => [libellé, mois en arrière]. */
    public const SINCE = [
        '12' => 'les 12 derniers mois (conseillé)',
        '6' => 'les 6 derniers mois',
        '3' => 'les 3 derniers mois',
        '0' => 'aujourd\'hui seulement',
    ];

    public function __construct(private readonly BankSyncService $banks) {}

    /** « aujourd'hui à 14:45 », « hier à 9:00 », « le 28/12 à 9:00 ». */
    public static function when(Carbon $at): string
    {
        $at = $at->copy()->timezone(config('app.timezone'));

        return ($at->isToday() ? 'aujourd\'hui' : ($at->isYesterday() ? 'hier' : 'le '.$at->format('d/m'))).' à '.$at->format('H:i');
    }

    /** Version courte, pour une liste : « 14:45 » aujourd'hui, sinon « 28/12 ». */
    public static function shortWhen(Carbon $at): string
    {
        $at = $at->copy()->timezone(config('app.timezone'));

        return $at->format($at->isToday() ? 'H:i' : 'd/m');
    }

    public function index(MoneyStatsService $stats): View
    {
        $links = MoneyBankLink::query()->with('account')->orderBy('id')->get();
        $cash = $this->banks->cash();

        return view('banks', [
            'banks' => collect($this->banks->clients())->map(fn ($client, $key) => [
                'client' => $client,
                'configured' => $client->isConfigured(),
                'error' => $client->error(),
                'links' => $links->where('provider', $key)->values(),
            ]),
            'followed' => $links->whereNotNull('account_id'),
            // Un compte de l'app ne suit qu'un seul compte de banque.
            'freeAccounts' => MoneyAccount::query()->active()->ordered()->whereNotIn('id', $links->pluck('account_id')->filter())->where('kind', '!=', 'especes')->get(),
            'cash' => $cash,
            'cashBalance' => $cash ? $stats->balanceOf($cash) : 0,
            'balances' => $links->whereNotNull('account_id')->mapWithKeys(fn ($link) => [$link->id => $stats->balanceOf($link->account)]),
        ]);
    }

    /** Clés tapées par le propriétaire : essayées tout de suite, gardées chiffrées, jamais réaffichées. */
    public function key(Request $request, string $provider): RedirectResponse
    {
        $client = $this->banks->clients()[$provider];
        $fields = $client->fields();
        $input = fn (string $name) => $provider.'_'.$name;
        $request->validate(collect($fields)->mapWithKeys(fn ($f, $name) => [$input($name) => ['nullable', 'string', 'max:500']])->all(), [], collect($fields)->mapWithKeys(fn ($f, $name) => [$input($name) => $f['label']])->all());
        $values = collect($fields)->map(fn ($f, $name) => trim((string) $request->input($input($name))));
        // Qonto : « identifiant:clé » collé d'un bloc.
        if ($provider === 'qonto' && $values['secret'] === '' && str_contains($values['login'], ':')) {
            $values = collect(array_combine(['login', 'secret'], array_map('trim', explode(':', $values['login'], 2))));
        }
        // Les identifiants reviennent dans le formulaire, jamais les clés secrètes.
        $shown = $values->filter(fn ($value, $name) => $value !== '' && ! $fields[$name]['secret'])->mapWithKeys(fn ($value, $name) => [$input($name) => $value])->all();
        $errors = $values->map(fn ($value, $name) => $this->keyError($client, $name, $value))->filter();
        if ($errors->isNotEmpty()) {
            return $this->back($provider)->withErrors($errors->mapWithKeys(fn ($message, $name) => [$input($name) => $message])->all())->withInput($shown);
        }

        // Vide : la valeur déjà enregistrée est gardée.
        $client->configure($values->filter(fn ($value) => $value !== '')->all());
        ActivityLogger::log('bank.key', 'Clé '.$client->name().' enregistrée');
        try {
            $links = $this->banks->discover($provider);
        } catch (BankException $e) {
            $client->fail($e);

            return $this->back($provider)->withErrors([$input($e->field ?? array_key_last($fields)) => $e->getMessage()])->withInput($shown);
        }

        return $this->back($provider)->with('status', $links->isEmpty()
            ? $client->name().' est relié, mais aucun compte en euros n\'y est ouvert.'
            : $client->name().' est relié. Choisissez maintenant le compte de l\'app qui reçoit ses opérations.');
    }

    /** Valeur oubliée, mal recopiée ou mise dans le mauvais champ : vu avant de déranger la banque. */
    private function keyError(BankClient $client, string $name, string $value): ?string
    {
        $fields = $client->fields();
        if ($value === '') {
            return $client->has($name) ? null : 'Il manque : '.$fields[$name]['label'].'.';
        }
        if (preg_match('/\s/', $value)) {
            return $fields[$name]['label'].' : il ne faut ni espace ni retour à la ligne, recopiez la valeur telle quelle.';
        }
        foreach ($fields as $other => $field) {
            if ($other !== $name && isset($field['prefix']) && str_starts_with($value, $field['prefix'])) {
                return $fields[$name]['label'].' : vous avez collé ici votre '.$field['label'].' (il commence par « '.$field['prefix'].' »).';
            }
        }

        return null;
    }

    /** Un compte de banque alimente un compte de l'app (existant ou nouveau), puis ses opérations arrivent. */
    public function connect(Request $request, MoneyBankLink $link): RedirectResponse
    {
        $client = $this->banks->clients()[$link->provider];
        abort_if($link->account_id !== null || ! $client->isConfigured(), 409);
        $request->validate([
            'app_account' => ['required', Rule::when($request->input('app_account') !== 'new', [Rule::exists('money_accounts', 'id')->whereNull('archived_at'), Rule::unique('money_bank_links', 'account_id')])],
            'since' => ['required', Rule::in(array_keys(self::SINCE))],
        ], ['app_account.unique' => 'Ce compte reçoit déjà les opérations d\'une autre banque : choisissez-en un autre.'], ['app_account' => 'compte de l\'app', 'since' => 'date de reprise']);
        $balance = $client->givesBalance() ? null : $this->amount($request, 'bank_balance', positive: false);
        $since = today()->subMonthsNoOverflow((int) $request->input('since'));

        $account = $request->input('app_account') === 'new'
            ? MoneyAccount::query()->create([
                'name' => mb_substr(str_contains(mb_strtolower($link->name), mb_strtolower($client->name())) ? $link->name : $client->name().' · '.$link->name, 0, 80),
                'kind' => 'courant', 'scope' => 'pro', 'opening_balance' => 0, 'opening_on' => $since, 'color' => $link->provider === 'qonto' ? '#6B5AED' : '#0B7BC1',
                'position' => (int) MoneyAccount::query()->max('position') + 1,
            ])
            : MoneyAccount::query()->findOrFail($request->integer('app_account'));

        set_time_limit(240);
        ActivityLogger::log('bank.link', 'Compte '.$client->name().' relié au compte « '.$account->name.' »');
        try {
            $result = $this->banks->connect($link, $account, $since, $balance);
        } catch (BankException $e) {
            return $this->back($link->provider)->withErrors(['bank' => $e->getMessage()]);
        }

        return $this->back($link->provider)->with('status', '« '.$account->name.' » est en direct : '.self::summary($result));
    }

    public function refresh(): RedirectResponse
    {
        set_time_limit(240);
        $known = MoneyBankLink::query()->count();
        try {
            $result = $this->banks->run(manual: true);
        } catch (BankException $e) {
            return back()->withErrors(['bank' => $e->getMessage()]);
        }

        $found = MoneyBankLink::query()->count() - $known;
        if ($found > 0) {
            return redirect()->route('banks.index')->with('status', ($found > 1 ? $found.' nouveaux comptes trouvés' : 'Un nouveau compte trouvé').' : choisissez où mettre ses opérations.');
        }

        return back()->with('status', $result['accounts'] ? 'Comptes à jour : '.self::summary($result['totals']) : 'Aucun nouveau compte trouvé.');
    }

    /** Solde corrigé (myPOS ne le donne pas). */
    public function balance(Request $request, MoneyBankLink $link): RedirectResponse
    {
        abort_if($link->account_id === null || $this->banks->clients()[$link->provider]->givesBalance(), 404);
        $this->banks->setBalance($link, $this->amount($request, 'bank_balance', positive: false));
        app(MoneyAlertService::class)->check();

        return $this->back($link->provider)->with('status', 'Solde corrigé.');
    }

    public function unlink(Request $request, MoneyBankLink $link): RedirectResponse
    {
        $account = $link->account?->name;
        $count = $this->banks->unlink($link, $request->boolean('remove'));
        ActivityLogger::log('bank.unlink', 'Compte de banque délié'.($account ? ' de « '.$account.' »' : ''));

        return $this->back($link->provider)->with('status', 'Ce compte n\'est plus suivi en direct.'.($request->boolean('remove') ? ' '.$count.' opération'.($count > 1 ? 's retirées' : ' retirée').'.' : ' Ses opérations sont gardées.'));
    }

    public function forget(string $provider): RedirectResponse
    {
        $name = $this->banks->clients()[$provider]->name();
        $this->banks->forget($provider);
        ActivityLogger::log('bank.forget', 'Clé '.$name.' effacée');

        return $this->back($provider)->with('status', 'La clé '.$name.' est effacée de l\'app. Supprimez-la aussi chez '.$name.' si vous ne vous en servez plus.');
    }

    /** Portefeuille d'espèces : créé ici, ou un compte « Espèces » déjà là. */
    public function cash(Request $request, Settings $settings): RedirectResponse
    {
        $request->validate(['cash_account' => ['nullable', 'integer', Rule::exists('money_accounts', 'id')->where('kind', 'especes')->whereNull('archived_at')], 'cash_scope' => ['nullable', Rule::in(array_keys(MoneyAccount::SCOPES))]]);
        $account = $request->filled('cash_account')
            ? MoneyAccount::query()->findOrFail($request->integer('cash_account'))
            : MoneyAccount::query()->create([
                'name' => 'Portefeuille espèces', 'kind' => 'especes', 'scope' => $request->input('cash_scope', 'perso'),
                'opening_balance' => $this->amount($request, 'cash_balance', positive: false, required: false) ?? 0, 'opening_on' => today(),
                'color' => '#B7791F', 'position' => (int) MoneyAccount::query()->max('position') + 1,
            ]);
        $settings->set(['argent.cash_account_id' => $account->id]);

        return redirect()->to(route('banks.index').'#especes')->with('status', '« '.$account->name.' » est prêt : les retraits au distributeur s\'y ajouteront tout seuls.');
    }

    /** @param  array{added: int, matched: int, removed: int}  $result */
    private static function summary(array $result): string
    {
        $parts = array_filter([
            $result['added'] ? $result['added'].' nouvelle'.($result['added'] > 1 ? 's' : '').' opération'.($result['added'] > 1 ? 's' : '') : null,
            $result['matched'] ? $result['matched'].' déjà connue'.($result['matched'] > 1 ? 's' : '').' de l\'app, sans doublon' : null,
            $result['removed'] ? $result['removed'].' annulée'.($result['removed'] > 1 ? 's' : '').' par la banque' : null,
        ]);

        return $parts === [] ? 'rien de nouveau.' : implode(', ', $parts).'.';
    }

    private function back(string $provider): RedirectResponse
    {
        return redirect()->to(route('banks.index').'#'.$provider);
    }
}
