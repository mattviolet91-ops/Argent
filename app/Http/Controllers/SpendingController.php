<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsMoneyInput;
use App\Services\IncomeAdvisor;
use App\Services\MoneyAdvisorService;
use App\Services\MoneySpendingService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/** Où va l'argent : que faire de la dernière rentrée, et tout ce qui est dépensé par catégorie. */
class SpendingController extends Controller
{
    use ReadsMoneyInput;

    public const PERIODS = [
        '30j' => '30 jours',
        'mois' => 'Ce mois-ci',
        'dernier' => 'Mois dernier',
        'trimestre' => '3 mois',
        'annee' => 'Cette année',
    ];

    public function __invoke(Request $request, IncomeAdvisor $incomes, MoneySpendingService $spending, MoneyAdvisorService $advisor): View
    {
        $scope = $this->scope($request);
        $period = (string) $request->query('periode', '30j');
        $period = isset(self::PERIODS[$period]) ? $period : '30j';
        [$from, $to, $before] = self::range($period);
        $plan = $incomes->latest();

        return view('spending', [
            'scope' => $scope,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'plan' => $plan,
            'history' => $incomes->history()->reject(fn ($old) => $old['ids'] === ($plan['ids'] ?? null))->values(),
            'spent' => $spending->summary($scope, $from, $to, $before),
            'savings' => $scope === 'pro' ? collect() : $spending->savings($advisor->report()['figures']['wants']),
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon, 2: list<array{0: Carbon, 1: Carbon}>} du, au, et les 3 périodes d'avant */
    private static function range(string $period): array
    {
        $month = today()->startOfMonth();
        $before = fn (\Closure $at) => array_map($at, [1, 2, 3]);

        return match ($period) {
            // Du 1er à aujourd'hui, comme les mêmes jours des mois d'avant.
            'mois' => [$month, today(), $before(function (int $i) use ($month) {
                $start = $month->copy()->subMonthsNoOverflow($i);

                return [$start, $start->copy()->addDays(min(today()->day, $start->daysInMonth) - 1)];
            })],
            'dernier' => [$month->copy()->subMonthNoOverflow(), $month->copy()->subDay(), $before(fn (int $i) => [
                $month->copy()->subMonthsNoOverflow($i + 1), $month->copy()->subMonthsNoOverflow($i)->subDay(),
            ])],
            'trimestre' => [today()->subMonthsNoOverflow(3)->addDay(), today(), []],
            'annee' => [today()->startOfYear(), today(), []],
            default => [today()->subDays(29), today(), $before(fn (int $i) => [today()->subDays(29 + 30 * $i), today()->subDays(30 * $i)])],
        };
    }
}
