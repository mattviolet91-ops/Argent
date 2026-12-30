<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsMoneyInput;
use App\Http\Controllers\Concerns\SendsPdf;
use App\Models\MoneyAccount;
use App\Models\MoneyBankLink;
use App\Services\ActivityLogger;
use App\Services\MoneyAlertService;
use App\Services\MoneyMonthReportService;
use App\Services\MoneyStatsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Comptes (courant, livret, espèces…) perso et pro, avec leur solde. */
class AccountController extends Controller
{
    use ReadsMoneyInput, SendsPdf;

    public function index(MoneyStatsService $stats): View
    {
        $accounts = MoneyAccount::query()->ordered()->get()
            ->each(fn (MoneyAccount $account) => $account->setAttribute('current_balance', $stats->balanceOf($account)));
        $active = $accounts->whereNull('archived_at');
        $groups = collect(MoneyAccount::GROUPS)
            ->map(fn ($label, $key) => ['label' => $label, 'accounts' => $active->filter(fn (MoneyAccount $a) => $a->group() === $key)->values()])
            ->filter(fn ($group) => $group['accounts']->isNotEmpty());

        return view('accounts.index', [
            'groups' => $groups,
            'archived' => $accounts->whereNotNull('archived_at'),
            'live' => MoneyBankLink::query()->followed()->get()->keyBy('account_id'),
            'totals' => [
                'all' => (int) $active->sum('current_balance'),
                'courant' => (int) $active->filter(fn ($a) => $a->group() === 'courant')->sum('current_balance'),
                'epargne' => (int) $active->filter(fn ($a) => $a->group() === 'epargne')->sum('current_balance'),
                'dette' => (int) $active->filter(fn ($a) => $a->group() === 'dette')->sum('current_balance'),
                'perso' => (int) $active->where('scope', 'perso')->sum('current_balance'),
                'pro' => (int) $active->where('scope', 'pro')->sum('current_balance'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $data['position'] = (int) MoneyAccount::query()->max('position') + 1;
        $account = MoneyAccount::query()->create($data);
        app(MoneyAlertService::class)->check();

        // Ajouté pendant l'import d'un relevé : retour au relevé, avec ce compte choisi.
        if ($request->input('retour') === 'releve') {
            return redirect()->route('import.create', ['compte' => $account->id])->with('status', 'Compte « '.$account->name.' » ajouté : choisissez maintenant son relevé.');
        }

        return redirect()->route('accounts.show', $account)->with('status', 'Compte ajouté.');
    }

    /** Un compte : solde, évolution sur 12 mois, derniers mouvements. */
    public function show(MoneyAccount $account): View
    {
        $points = [];
        $end = today();
        for ($i = 11; $i >= 0; $i--) {
            $day = $i === 0 ? $end->copy() : $end->copy()->subMonthsNoOverflow($i)->endOfMonth()->startOfDay();
            $points[] = ['day' => $day, 'balance' => $day->lt($account->opening_on) ? null : $account->balance($day)];
        }

        return view('accounts.show', [
            'account' => $account,
            'live' => MoneyBankLink::query()->followed()->firstWhere('account_id', $account->id),
            'balance' => $account->balance(),
            'points' => $points,
            'latest' => $account->transactions()->with('category')->latest('occurred_on')->latest('id')->limit(15)->get(),
            'count' => $account->transactions()->count(),
        ]);
    }

    /** Relevé d'un compte en PDF, d'un mois à un autre : ?compte=1&du=2026-09&au=2026-11. */
    public function statement(Request $request, MoneyMonthReportService $reports): Response
    {
        $account = MoneyAccount::query()->findOrFail($request->integer('compte'));
        $month = fn (string $key) => preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', (string) $request->query($key), $m)
            ? Carbon::create((int) $m[1], (int) $m[2], 1)->startOfDay() : today()->startOfMonth();
        // « De » et « À » inversés : remis dans l'ordre.
        [$from, $to] = [$month('du')->min($month('au')), $month('du')->max($month('au'))->endOfMonth()->startOfDay()->min(today())];
        abort_if($from->isAfter(today()), 404);
        ActivityLogger::log('argent.pdf', 'Relevé PDF du compte « '.$account->name.' » téléchargé');
        $name = 'releve-'.(Str::slug($account->name) ?: 'compte').'-'.$from->format('Y-m').($from->isSameMonth($to) ? '' : '-a-'.$to->format('Y-m')).'.pdf';

        return $this->pdfResponse($reports->statement($account, $from, $to), $name, $request->boolean('telecharger'));
    }

    public function update(Request $request, MoneyAccount $account): RedirectResponse
    {
        $data = $this->validated($request);
        $data['archived_at'] = $request->boolean('archived') ? ($account->archived_at ?? now()) : null;
        $account->update($data);
        app(MoneyAlertService::class)->check();

        return redirect()->route('accounts.show', $account)->with('status', 'Compte enregistré.');
    }

    /** Supprimer un compte vide ; un compte avec des mouvements est seulement archivé. */
    public function destroy(MoneyAccount $account): RedirectResponse
    {
        if ($account->transactions()->exists()) {
            $account->update(['archived_at' => $account->archived_at ?? now()]);

            return redirect()->route('accounts.index')->with('status', 'Le compte a des mouvements : il est archivé (masqué) au lieu d\'être supprimé.');
        }
        $account->delete();

        return redirect()->route('accounts.index')->with('status', 'Compte supprimé.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'kind' => ['required', Rule::in(array_keys(MoneyAccount::TYPES))],
            'scope' => ['required', Rule::in(array_keys(MoneyAccount::SCOPES))],
            'opening_on' => ['required', 'date'],
            'color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ], [], ['name' => 'nom', 'opening_on' => 'date du solde']);
        $data['opening_balance'] = $this->amount($request, 'opening_balance', positive: false, required: false) ?? 0;
        // Crédit, carte à débit différé : « 12 000 » restant à rembourser = solde de −12 000.
        if ((MoneyAccount::TYPES[$data['kind']][1] ?? null) === 'dette' && $data['opening_balance'] > 0) {
            $data['opening_balance'] = -$data['opening_balance'];
        }
        $data['alert_below'] = $this->amount($request, 'alert_below', positive: false, required: false);
        // Compte mixte : perso et pro sur le même compte, chaque opération est classée.
        $data['mixed'] = $request->boolean('mixed');

        return $data;
    }
}
