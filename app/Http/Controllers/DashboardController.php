<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsMoneyInput;
use App\Http\Controllers\Concerns\ResolvesPeriod;
use App\Models\MoneyBankLink;
use App\Models\MoneyGoal;
use App\Models\MoneyPerson;
use App\Models\MoneyTransaction;
use App\Services\BankSyncService;
use App\Services\IncomeAdvisor;
use App\Services\MoneyAdvisorService;
use App\Services\MoneyAlertService;
use App\Services\MoneyStatsService;
use App\Services\MoneySubscriptionService;
use App\Services\MoneySyncService;
use App\Services\MoneyTrendService;
use App\Services\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Tableau de bord Argent : soldes, gagné / dépensé, graphiques, budgets, objectifs, devis. */
class DashboardController extends Controller
{
    use ReadsMoneyInput, ResolvesPeriod;

    public const PERIODS = [
        'semaine' => 'Semaine',
        'mois' => 'Mois',
        'annee' => 'Année',
    ];

    public function __invoke(Request $request, MoneyStatsService $stats, MoneySyncService $sync, Settings $settings, MoneyTrendService $trends, MoneySubscriptionService $subscriptions): View
    {
        $scope = $this->scope($request);
        [$period, $from, $to] = $this->period($request, 'mois');
        [$prevFrom, $prevTo] = MoneyStatsService::previousPeriod($period, $from, $to);

        $totals = $stats->totals($scope, $from, $to);
        $previous = $stats->totals($scope, $prevFrom, $prevTo);
        // Même période l'an dernier (pour l'année, c'est déjà la comparaison « vs avant »).
        $lastYear = in_array($period, ['semaine', 'mois'], true)
            ? $stats->totals($scope, $from->copy()->subYearNoOverflow(), $to->copy()->subYearNoOverflow())
            : null;
        $accounts = $stats->accounts($scope);
        $quotes = $scope !== 'perso' ? $stats->quotes($from, $to) : null;
        $lastSync = $settings->get('argent.last_sync_at');
        $people = MoneyPerson::query()->whereNull('archived_at')->withSum('entries', 'amount')->get()
            ->filter(fn (MoneyPerson $p) => $p->balance() !== 0)->sortByDesc(fn (MoneyPerson $p) => abs($p->balance()))->values();

        return view('dashboard', [
            'scope' => $scope,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'totals' => $totals,
            'previous' => $previous,
            'lastYear' => $lastYear && ($lastYear['income'] || $lastYear['expense']) ? $lastYear : null,
            'lastYearLabel' => $period === 'mois' ? rtrim($from->copy()->subYear()->locale('fr')->isoFormat('MMM YYYY'), '.') : 'la même semaine en '.($from->year - 1),
            'balance' => (int) $accounts->sum('current_balance'),
            'accounts' => $accounts,
            'monthly' => $stats->monthly($scope),
            'categories' => $stats->byCategory($scope, $from, $to),
            'budgets' => $stats->budgets(),
            'goals' => MoneyGoal::query()->whereNull('archived_at')->with('account')->orderBy('id')->get()
                ->map(fn (MoneyGoal $goal) => ['goal' => $goal] + $stats->goal($goal)),
            'upcoming' => $stats->upcoming(today()->endOfMonth())->filter(fn ($item) => $item['date']->isAfter(today()))
                ->filter(fn ($item) => $scope === 'all' || $item['recurring']->account?->scope === $scope || $item['recurring']->toAccount?->scope === $scope)->take(6),
            'forecast' => $stats->endOfMonthForecast($scope),
            'quotes' => $quotes,
            'syncAccount' => $sync->account(),
            'lastSync' => $lastSync ? Carbon::parse($lastSync) : null,
            'devisUrl' => rtrim((string) $settings->get('devis.url', ''), '/'),
            'alerts' => app(MoneyAlertService::class)->current(),
            'trends' => $trends->notable($scope, limit: 3),
            'subscriptions' => $subscriptions->count(),
            'lastStatement' => ($imported = MoneyTransaction::query()->where('source', 'import')->max('created_at')) ? Carbon::parse($imported) : null,
            'live' => MoneyBankLink::query()->followed()->get(),
            'bankError' => app(BankSyncService::class)->firstError(),
            'toClassify' => ClassifyController::pending()->count(),
            'advisor' => app(MoneyAdvisorService::class)->report(),
            // Le conseil d'une rentrée de la semaine.
            'income' => ($given = app(IncomeAdvisor::class)->history()->first()) && $given['on'] >= today()->subDays(7)->toDateString() ? $given : null,
            'people' => $people,
            'owedToMe' => (int) $people->sum(fn (MoneyPerson $p) => max(0, $p->balance())),
            'iOwe' => (int) $people->sum(fn (MoneyPerson $p) => max(0, -$p->balance())),
            'latest' => MoneyTransaction::query()->inScope($scope)->with(['account', 'category'])
                ->whereDate('occurred_on', '<=', today())->latest('occurred_on')->latest('id')->limit(8)->get(),
            'accountOptions' => $this->accountOptions(),
            'categoryOptions' => $this->categoryOptions(),
        ]);
    }
}
