<?php

namespace App\Services;

use App\Models\MoneyCategory;
use App\Models\MoneyTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Où va l'argent : toutes les dépenses d'une période par catégorie, rangées en essentiel,
 * envies, activité et le reste, comparées à d'habitude ; et où faire des économies.
 * Les virements entre ses propres comptes ne sont pas des dépenses.
 */
class MoneySpendingService
{
    /** Groupes affichés : clé => [libellé, explication]. */
    public const GROUPS = [
        'needs' => ['L\'essentiel', 'logement, courses, énergie, voiture…'],
        'wants' => ['Les envies', 'restaurants, loisirs, shopping, abonnements…'],
        'pro' => ['L\'activité', 'matériaux, outillage, frais pro'],
        'other' => ['Le reste', 'à classer ou divers'],
    ];

    /** Baisse proposée sur une envie, en %. */
    public const CUT = 20;

    public function __construct(
        private readonly MoneyOwnTransfers $transfers,
        private readonly MoneyTrendService $trends,
        private readonly AdvisorMemory $memory,
    ) {}

    /**
     * @param  list<array{0: Carbon, 1: Carbon}>  $before  périodes d'avant, de même longueur (« d'habitude »)
     * @return array{total: int, usual: ?int, change: ?int, transfers: int, items: Collection<int, array<string, mixed>>, groups: Collection<string, array<string, mixed>>}
     */
    public function summary(string $scope, Carbon $from, Carbon $to, array $before = []): array
    {
        $now = $this->sums($scope, $from, $to);
        // Seulement les périodes où l'app avait des dépenses : une app récente n'a pas encore d'habitudes.
        $past = array_values(array_filter(array_map(fn ($period) => $this->sums($scope, ...$period), $before)));
        $comparable = count($past) >= 2;
        $total = (int) array_sum($now);
        $names = MoneyCategory::query()->get()->keyBy('id');

        $rows = collect($now)->map(function (int $amount, string $key) use ($past, $comparable, $total, $names) {
            [$pocket, $id] = explode(':', $key);
            $category = $names->get((int) $id);
            $usual = $comparable ? intdiv((int) array_sum(array_map(fn ($sums) => $sums[$key] ?? 0, $past)), count($past)) : null;
            $row = [
                'id' => $category?->id,
                'name' => $category?->name ?? 'Sans catégorie',
                'color' => $category?->color ?? '#B0BEC5',
                'pocket' => $pocket,
                'group' => $pocket === 'pro' ? 'pro' : ($category ? MoneyAdvisorService::kindOf($category->name) : 'other'),
                'amount' => $amount,
                'current' => $amount,
                'share' => self::share($amount, $total),
                'usual' => $usual,
                'months' => count(array_filter($past, fn ($sums) => ($sums[$key] ?? 0) > 0)),
                'change' => $usual === null ? null : MoneyStatsService::change($amount, $usual),
            ];

            return $row + ['notable' => $usual !== null && MoneyTrendService::isNotable($row)];
        })->sortByDesc('amount')->values();

        $usual = $comparable ? intdiv((int) array_sum(array_map('array_sum', $past)), count($past)) : null;

        return [
            'total' => $total,
            'usual' => $usual,
            'change' => $usual === null ? null : MoneyStatsService::change($total, $usual),
            'transfers' => $this->transfers->pairs()->filter(fn ($p) => $p['date'] >= $from->toDateString() && $p['date'] <= $to->toDateString())->count(),
            // Une seule ligne par catégorie, perso et pro ensemble (graphique, notification).
            'items' => $rows->groupBy(fn ($row) => $row['id'] ?? '')->map(fn ($same) => ['amount' => (int) $same->sum('amount')] + $same->first())->sortByDesc('amount')->values(),
            'groups' => collect(self::GROUPS)->map(fn ($group, $key) => [
                'label' => $group[0], 'hint' => $group[1],
                'rows' => $found = $rows->where('group', $key)->values(),
                'amount' => $sum = (int) $found->sum('amount'),
                'share' => self::share($sum, $total),
            ])->filter(fn ($group) => $group['amount'] > 0),
        ];
    }

    /**
     * Où faire des économies : ce qui dérape ce mois-ci, puis les plus grosses envies (sauf celles
     * que la personne assume). $wants : les envies par mois, telles que le conseiller les compte.
     *
     * @param  list<array{id: int, name: string, monthly: int, budget: bool}>  $wants
     * @return Collection<int, array{key: string, title: string, monthly: int, usual: ?int, saving: int, budget: bool}>
     */
    public function savings(array $wants): Collection
    {
        $rising = $this->trends->notable('perso', limit: 2)->where('up', true)
            ->map(fn ($row) => ['key' => 'rising', 'id' => $row['id'], 'title' => $row['sentence'], 'monthly' => $row['current'], 'usual' => $row['usual'], 'saving' => $row['current'] - $row['usual'], 'budget' => false]);
        $chosen = array_map('intval', $this->memory->get('wants_ok'));
        $cuts = collect($wants)->reject(fn ($want) => in_array($want['id'], $chosen, true) || $rising->contains('id', $want['id']) || $want['monthly'] < 3000)->take(3)
            ->map(fn ($want) => ['key' => 'cut', 'id' => $want['id'], 'title' => $want['name'], 'monthly' => $want['monthly'], 'usual' => null,
                'saving' => intdiv($want['monthly'] * self::CUT, 100), 'budget' => $want['budget']]);

        return $rising->concat($cuts)->values();
    }

    private static function share(int $part, int $total): int
    {
        return $total > 0 ? (int) round($part * 100 / $total) : 0;
    }

    /** @return array<string, int> « perso:12 » => dépensé (« perso:0 » : sans catégorie) */
    private function sums(string $scope, Carbon $from, Carbon $to): array
    {
        $own = $this->transfers->pairs()->pluck('out');
        $sums = [];
        foreach ($scope === 'all' ? ['perso', 'pro'] : [$scope] as $pocket) {
            $rows = MoneyTransaction::query()->real()->inScope($pocket)->betweenDates($from, $to)->where('amount', '<', 0)->whereNotIn('money_transactions.id', $own)
                ->toBase()->groupBy('category_id')->selectRaw('category_id, SUM(-amount) as total')->get();
            foreach ($rows as $row) {
                $sums[$pocket.':'.(int) $row->category_id] = (int) $row->total;
            }
        }

        return $sums;
    }
}
