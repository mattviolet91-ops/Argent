<?php

namespace App\Services;

use App\Models\MoneyAccount;
use App\Models\MoneyTransaction;
use App\Support\Money;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bilan d'un mois en PDF (à garder, ou pour le comptable) : gagné, dépensé,
 * comparaisons, catégories, budgets, comptes en fin de mois, plus grosses
 * dépenses, chantiers, notes de frais, devis, et si demandé tous les mouvements.
 */
class MoneyMonthReportService
{
    public function __construct(private readonly MoneyStatsService $stats) {}

    /** @return array<string, mixed> */
    public function data(Carbon $month, string $scope, bool $detail): array
    {
        $from = $month->copy()->startOfMonth();
        $to = $month->copy()->endOfMonth();
        $until = $to->copy()->min(today());
        $totals = $this->stats->totals($scope, $from, $to);
        $previous = $this->stats->totals($scope, $from->copy()->subMonthNoOverflow(), $from->copy()->subMonthNoOverflow()->endOfMonth());
        $lastYear = $this->stats->totals($scope, $from->copy()->subYearNoOverflow(), $from->copy()->subYearNoOverflow()->endOfMonth());

        $real = MoneyTransaction::query()->real()->inScope($scope)->betweenDates($from, $to);
        $expenses = $this->stats->byCategory($scope, $from, $to);
        $budgets = $scope === 'pro' ? collect() : $this->stats->budgets($from);

        return [
            'month' => $from,
            'scope' => $scope,
            'scopeLabel' => ['all' => 'Perso + pro', 'perso' => 'Perso', 'pro' => 'Pro'][$scope],
            'totals' => $totals,
            'previous' => $previous,
            'lastYear' => $lastYear,
            'split' => $scope === 'all' ? ['Perso' => $this->stats->totals('perso', $from, $to), 'Pro' => $this->stats->totals('pro', $from, $to)] : null,
            'brief' => $this->brief($totals, $previous, $expenses, $budgets),
            'chart' => $this->chart($this->stats->monthly($scope, 6, $until)),
            'expenses' => $expenses,
            'incomes' => $this->stats->byCategory($scope, $from, $to, 'income'),
            'budgets' => $budgets,
            'accounts' => $this->balances($scope, $until),
            'balanceDate' => $until,
            'top' => (clone $real)->where('amount', '<', 0)->with(['category', 'account'])->orderBy('amount')->limit(10)->get(),
            'tags' => DB::table('money_tag_transaction as tt')
                ->join('money_transactions as t', 't.id', '=', 'tt.transaction_id')->join('money_tags as g', 'g.id', '=', 'tt.tag_id')
                ->where('t.kind', '!=', 'transfer')->whereBetween('t.occurred_on', [$from->toDateString(), $to->toDateString()])
                ->whereIn('t.id', (clone $real)->select('money_transactions.id'))
                ->groupBy('g.id', 'g.name')
                ->selectRaw('g.name, COALESCE(SUM(CASE WHEN t.amount > 0 THEN t.amount ELSE 0 END), 0) as income, COALESCE(SUM(CASE WHEN t.amount < 0 THEN -t.amount ELSE 0 END), 0) as expense')
                ->orderBy('g.name')->get(),
            'claimsPending' => (int) -MoneyTransaction::query()->where('claim', 'a_rembourser')->whereDate('occurred_on', '<=', $to)->sum('amount'),
            'claimsSettled' => (int) -MoneyTransaction::query()->where('claim', 'rembourse')->whereBetween('claim_settled_on', [$from->toDateString(), $to->toDateString()])->sum('amount'),
            'quotes' => $scope !== 'perso' ? $this->stats->quotes($from, $to) : null,
            'transactions' => $detail
                ? MoneyTransaction::query()->inScope($scope)->betweenDates($from, $to)->with(['category', 'account'])->orderBy('occurred_on')->orderBy('id')->get()
                : null,
        ];
    }

    /** Le PDF (contenu binaire). */
    public function pdf(Carbon $month, string $scope, bool $detail): string
    {
        return $this->render('pdf.month', $this->data($month, $scope, $detail));
    }

    /** Relevé d'un compte : solde au départ, chaque opération avec le solde après, totaux par mois. */
    public function statement(MoneyAccount $account, Carbon $from, Carbon $to): string
    {
        // Avant la date de départ du compte, l'app ne connaît pas son solde.
        $from = $from->copy()->max($account->opening_on)->startOfDay()->min($to);
        $open = $account->balance($from->copy()->subDay());
        $transactions = $account->transactions()->with(['category', 'tags'])->betweenDates($from, $to)->orderBy('occurred_on')->orderBy('id')->get();
        $months = $transactions->groupBy(fn (MoneyTransaction $t) => $t->occurred_on->format('Y-m'));

        $rows = [];
        $balance = $open;
        $current = null;
        foreach ($transactions as $t) {
            $balance += $t->amount;
            $key = $t->occurred_on->format('Y-m');
            // Une ligne par mois, avec ses totaux (relevé de plusieurs mois).
            $rows[] = ['t' => $t, 'balance' => $balance, 'month' => $key === $current || $months->count() < 2 ? null : [
                'name' => ucfirst($t->occurred_on->locale('fr')->isoFormat('MMMM YYYY')),
                'in' => (int) $months[$key]->where('amount', '>', 0)->sum('amount'), 'out' => (int) -$months[$key]->where('amount', '<', 0)->sum('amount'),
            ]];
            $current = $key;
        }

        return $this->render('pdf.statement', [
            'account' => $account, 'from' => $from, 'to' => $to, 'open' => $open, 'close' => $balance, 'rows' => $rows,
            'in' => (int) $transactions->where('amount', '>', 0)->sum('amount'), 'out' => (int) -$transactions->where('amount', '<', 0)->sum('amount'),
        ]);
    }

    /**
     * Le mois en 2 ou 3 phrases.
     *
     * @return list<string>
     */
    private function brief(array $totals, array $previous, Collection $expenses, Collection $budgets): array
    {
        $m = fn (int $cents) => str_replace("\u{202F}", "\u{00A0}", Money::rounded($cents));
        if (! $totals['income'] && ! $totals['expense']) {
            return ['Aucun mouvement ce mois-ci.'];
        }
        $lines = [$totals['net'] >= 0
            ? 'Vous avez gardé '.$m($totals['net']).' sur '.$m($totals['income']).' entrés.'
            : 'Il est sorti '.$m(-$totals['net']).' de plus que ce qui est entré.'];
        if ($expenses->isNotEmpty() && $totals['expense'] > 0) {
            $top = $expenses->first();
            $lines[] = 'Premier poste : '.$top['name'].', '.$m($top['amount']).' ('.(int) round($top['amount'] * 100 / $totals['expense']).' % des dépenses).';
        }
        if ($previous['expense'] > 0) {
            $gap = $totals['expense'] - $previous['expense'];
            $lines[] = abs($gap) < 1000 ? 'Dépenses stables par rapport au mois d\'avant.' : $m(abs($gap)).' de dépenses en '.($gap > 0 ? 'plus' : 'moins').' que le mois d\'avant.';
        }
        $over = $budgets->filter(fn ($b) => $b['percent'] > 100);
        if ($over->isNotEmpty()) {
            $lines[] = 'Budget dépassé : '.$over->map(fn ($b) => $b['category']->name)->implode(', ').'.';
        }

        return $lines;
    }

    /**
     * Entrées et sorties des derniers mois, en image (null s'il n'y a rien à comparer).
     *
     * @param  list<array{month: Carbon, income: int, expense: int, net: int}>  $months
     */
    private function chart(array $months): ?string
    {
        $active = array_filter($months, fn ($m) => $m['income'] || $m['expense']);
        if (count($active) < 2) {
            return null;
        }
        $max = max(1, ...array_column($months, 'income'), ...array_column($months, 'expense'));
        [$width, $height, $base] = [720, 170, 130];
        $slot = $width / count($months);
        $svg = '';
        foreach ($months as $i => $m) {
            $x = $i * $slot + $slot / 2;
            foreach ([['income', -34, '#16a34a'], ['expense', 4, '#dc2626']] as [$key, $offset, $color]) {
                $h = $m[$key] > 0 ? max(2, $m[$key] / $max * 105) : 0;
                $svg .= sprintf('<rect x="%.1f" y="%.1f" width="30" height="%.1f" fill="%s"/>', $x + $offset, $base - $h, $h, $color);
                $svg .= $m[$key] > 0 ? sprintf('<text x="%.1f" y="%.1f" font-size="9" fill="#475569" text-anchor="middle">%s</text>', $x + $offset + 15, $base - $h - 4, number_format($m[$key] / 100, 0, ',', ' ')) : '';
            }
            $svg .= sprintf('<text x="%.1f" y="%d" font-size="11" fill="#1f2937" text-anchor="middle">%s</text>', $x, $base + 16, e(rtrim($m['month']->copy()->locale('fr')->isoFormat('MMM'), '.')));
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$height.'" viewBox="0 0 '.$width.' '.$height.'" font-family="DejaVu Sans">'.$svg
            .'<line x1="0" y1="'.$base.'" x2="'.$width.'" y2="'.$base.'" stroke="#cbd5e1"/>'
            .'<rect x="0" y="158" width="9" height="9" fill="#16a34a"/><text x="14" y="166" font-size="10" fill="#475569">Entrées (€)</text>'
            .'<rect x="95" y="158" width="9" height="9" fill="#dc2626"/><text x="109" y="166" font-size="10" fill="#475569">Sorties (€)</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data): string
    {
        $html = view($view, $data)->render();
        $cache = storage_path('app/dompdf');
        if (! is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }
        $options = new Options;
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setFontCache($cache);
        $options->setTempDir($cache);
        $options->setChroot(base_path());

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();
        $dompdf->getCanvas()->page_text(500, 815, 'Page {PAGE_NUM} / {PAGE_COUNT}', null, 8, [0.45, 0.45, 0.45]);

        return (string) $dompdf->output();
    }

    /**
     * Solde de chaque compte à la date.
     *
     * @return list<array{name: string, group: string, balance: int}>
     */
    private function balances(string $scope, Carbon $at): array
    {
        $accounts = MoneyAccount::query()->ordered()->whereDate('opening_on', '<=', $at)
            ->when($scope !== 'all', fn ($q) => $q->where('scope', $scope))->get();
        $sums = MoneyTransaction::query()->join('money_accounts', 'money_accounts.id', '=', 'money_transactions.account_id')
            ->whereColumn('money_transactions.occurred_on', '>=', 'money_accounts.opening_on')
            ->whereDate('money_transactions.occurred_on', '<=', $at)
            ->groupBy('money_transactions.account_id')
            ->selectRaw('money_transactions.account_id as id, SUM(money_transactions.amount) as total')->pluck('total', 'id');

        return $accounts->filter(fn (MoneyAccount $a) => ! $a->archived_at || (int) ($sums[$a->id] ?? 0) + $a->opening_balance !== 0)
            ->map(fn (MoneyAccount $a) => [
                'name' => $a->name,
                'group' => MoneyAccount::GROUPS[$a->group()] ?? '',
                'balance' => (int) $a->opening_balance + (int) ($sums[$a->id] ?? 0),
            ])->values()->all();
    }
}
