<?php

namespace App\Services;

use App\Models\MoneyAccount;
use App\Models\MoneyTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Virements entre ses propres comptes arrivés par deux relevés : la sortie d'un compte et
 * l'entrée sur l'autre y sont deux opérations sans lien, comptées comme une dépense et un
 * revenu. Repérés ici (même montant, à quelques jours), puis confirmés par le propriétaire.
 */
class MoneyOwnTransfers
{
    /** Écart de dates accepté entre les deux relevés (week-end compris). */
    private const DAYS = 4;

    /** En dessous, deux montants identiques sont trop souvent un hasard. */
    private const MIN = 5000;

    private const REFUSED = 'not_transfers';

    /** Sens déjà confirmés (« compte 3 vers compte 2 »). */
    private const ROUTES = 'transfer_routes';

    /** @var Collection<int, array{key: string, out: int, in: int, from: int, to: int, amount: int, date: string}>|null */
    private ?Collection $pairs = null;

    public function __construct(private readonly AdvisorMemory $memory) {}

    /**
     * Paires repérées depuis 13 mois, pas encore confirmées ni refusées.
     *
     * @return Collection<int, array{key: string, out: int, in: int, from: int, to: int, amount: int, date: string}>
     */
    public function pairs(): Collection
    {
        if ($this->pairs !== null) {
            return $this->pairs;
        }
        $refused = array_flip($this->memory->get(self::REFUSED));
        $rows = MoneyTransaction::query()->real()->whereIn('source', ['import', 'banque', 'manual'])->whereNull('claim')
            ->where(fn ($q) => $q->where('amount', '>=', self::MIN)->orWhere('amount', '<=', -self::MIN))
            ->whereDate('occurred_on', '>=', today()->subMonthsNoOverflow(13)->startOfMonth())->whereDate('occurred_on', '<=', today())
            ->orderBy('occurred_on')->orderBy('id')->toBase()->get(['id', 'account_id', 'amount', 'occurred_on']);

        $pairs = collect();
        foreach ($rows->groupBy(fn ($r) => abs((int) $r->amount)) as $amount => $group) {
            $in = $group->filter(fn ($r) => $r->amount > 0)->keyBy('id');
            foreach ($group->filter(fn ($r) => $r->amount < 0) as $out) {
                $match = $in->filter(fn ($r) => $r->account_id !== $out->account_id && self::gap($r, $out) <= self::DAYS && ! isset($refused[$out->id.'-'.$r->id]))
                    ->sortBy(fn ($r) => self::gap($r, $out))->first();
                if ($match) {
                    $in->forget($match->id);
                    $pairs->push(['key' => $out->id.'-'.$match->id, 'out' => (int) $out->id, 'in' => (int) $match->id, 'from' => (int) $out->account_id,
                        'to' => (int) $match->account_id, 'amount' => (int) $amount, 'date' => substr((string) $match->occurred_on, 0, 10)]);
                }
            }
        }

        return $this->pairs = $pairs->sortBy('date')->values();
    }

    private static function gap(object $a, object $b): int
    {
        return (int) abs(Carbon::parse($a->occurred_on)->diffInDays(Carbon::parse($b->occurred_on)));
    }

    /**
     * Les paires, groupées par sens (« Compte pro » vers « Compte perso ») : une seule question par groupe.
     *
     * @return Collection<string, array{from: MoneyAccount, to: MoneyAccount, pairs: Collection<int, array<string, mixed>>}>
     */
    public function groups(): Collection
    {
        $accounts = MoneyAccount::query()->get()->keyBy('id');

        return $this->pairs()->groupBy(fn ($p) => $p['from'].'_'.$p['to'])
            ->map(fn ($pairs) => ['from' => $accounts[$pairs[0]['from']], 'to' => $accounts[$pairs[0]['to']], 'pairs' => $pairs]);
    }

    /** « Oui, ce sont mes virements » : chaque paire devient un virement, plus compté comme dépense ni revenu. */
    public function confirm(string $group): int
    {
        $pairs = $this->groups()->get($group)['pairs'] ?? collect();
        if ($pairs->isNotEmpty()) {
            $this->memory->add(self::ROUTES, [$group]);
        }

        return $this->link($pairs);
    }

    /**
     * Comptes suivis en direct : un sens de virement déjà confirmé une fois (« myPOS vers Qonto »)
     * n'est plus redemandé, chaque nouvelle paire venue des deux banques est reliée toute seule.
     */
    public function confirmKnownRoutes(): int
    {
        $this->pairs = null;
        $routes = array_flip($this->memory->get(self::ROUTES));
        $pairs = $routes === [] ? collect() : $this->pairs()->filter(fn ($p) => isset($routes[$p['from'].'_'.$p['to']]));
        $live = MoneyTransaction::query()->whereIn('id', $pairs->flatMap(fn ($p) => [$p['out'], $p['in']]))->whereNotNull('bank_ref')->pluck('id')->flip();

        return $this->link($pairs->filter(fn ($p) => isset($live[$p['out']], $live[$p['in']])));
    }

    /** @param  Collection<int, array<string, mixed>>  $pairs */
    private function link(Collection $pairs): int
    {
        DB::transaction(function () use ($pairs) {
            foreach ($pairs as $pair) {
                $link = ['kind' => 'transfer', 'transfer_key' => (string) Str::uuid(), 'category_id' => null, 'scope' => null];
                MoneyTransaction::query()->whereKey([$pair['out'], $pair['in']])->get()->each(fn (MoneyTransaction $t) => $t->update($link));
            }
        });
        $this->pairs = null;

        return $pairs->count();
    }

    public function refuse(string $group): void
    {
        $this->memory->add(self::REFUSED, ($this->groups()->get($group)['pairs'] ?? collect())->pluck('key')->all());
        $this->pairs = null;
    }
}
