<?php

namespace App\Services;

use App\Models\MoneyAccount;
use App\Models\MoneyBankLink;
use App\Models\MoneyGoal;
use App\Models\MoneyTransaction;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Le conseil à chaque rentrée d'argent : combien garder sur le compte pro, combien se verser,
 * combien mettre de côté, ce qui reste. Envoyé une seule fois en notification avec le point
 * sur les dépenses, et gardé sur la page « Où va l'argent ». Les chiffres sont ceux du
 * conseiller (fixe conseillé, avance du compte pro, épargne de précaution).
 */
class IncomeAdvisor
{
    /** En dessous (en centimes) : intérêts, petits gestes… rien à conseiller. */
    public const MIN = 2000;

    /** Une opération plus vieille (ancien relevé, premier lien avec la banque) n'est plus une nouvelle. */
    public const FRESH_DAYS = 8;

    /** La nuit, les virements reçus attendent le matin. */
    private const DAY = [8, 22];

    private const SEEN = 'advisor.income_seen';

    private const HISTORY = 'advisor.incomes';

    private const KEPT = 8;

    /** Partie du conseil => couleur. */
    public const COLORS = [
        'pro' => '#1E7F4F', 'overdraft' => '#C0392B', 'living' => '#2E7DBA', 'safety' => '#E0A100', 'goal' => '#8E5BB5', 'free' => '#D9668B',
    ];

    public function __construct(
        private readonly Settings $settings,
        private readonly MoneyAdvisorService $advisor,
        private readonly AdvisorProfile $profile,
        private readonly MoneyOwnTransfers $transfers,
        private readonly MoneyStatsService $stats,
        private readonly MoneySpendingService $spending,
        private readonly MoneyLockService $lock,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('alerts.income', true);
    }

    /** Nouvelles rentrées d'argent : un seul conseil pour toutes, gardé et envoyé. Retourne le nombre de notifications. */
    public function check(): int
    {
        if (! $this->lock->isConfigured()) {
            return 0;
        }

        // Deux mises à jour en même temps ne préviennent pas deux fois.
        return (int) Cache::lock('advisor.income', 60)->get(function () {
            $last = (int) MoneyTransaction::query()->max('id');
            $fresh = $this->fresh();
            $typed = $fresh->contains(fn (MoneyTransaction $t) => in_array($t->source, ['manual', 'import'], true));
            if ($fresh->isNotEmpty() && ! $typed && (now()->hour < self::DAY[0] || now()->hour >= self::DAY[1])) {
                return 0;
            }
            if ($last > (int) $this->settings->get(self::SEEN, 0)) {
                $this->settings->set([self::SEEN => $last]);
            }
            if ($fresh->isEmpty()) {
                return 0;
            }
            $plan = $this->plan($fresh);
            $this->settings->set([self::HISTORY => array_slice([$plan, ...(array) $this->settings->get(self::HISTORY, [])], 0, self::KEPT)]);
            if (! $this->enabled()) {
                return 0;
            }
            app(PushService::class)->send(count($plan['ids']) > 1 ? 'Rentrées d\'argent' : 'Rentrée d\'argent', $this->message($plan), route('spending'), $this->lock->ownerId());

            return 1;
        });
    }

    /**
     * Rentrées pas encore conseillées : récentes, réelles (ni virement entre ses comptes, ni remboursement).
     *
     * @return Collection<int, MoneyTransaction>
     */
    private function fresh(): Collection
    {
        $seen = $this->settings->get(self::SEEN);
        if ($seen === null) {
            // Premier passage : tout ce qui était déjà dans l'app est connu.
            $seen = (int) MoneyTransaction::query()->where('created_at', '<', now()->subMinutes(10))->max('id');
            $this->settings->set([self::SEEN => $seen]);
        }

        return $this->incomes(self::FRESH_DAYS)->filter(fn (MoneyTransaction $t) => $t->id > (int) $seen)->values();
    }

    /** @return Collection<int, MoneyTransaction> rentrées des derniers jours, la plus récente d'abord */
    private function incomes(int $days): Collection
    {
        $accounts = MoneyAccount::query()->active()->get()->reject(fn (MoneyAccount $a) => in_array($a->group(), ['epargne', 'dette'], true) || $a->kind === 'titres_resto')->pluck('id');
        $own = $this->transfers->pairs()->pluck('in')->flip();
        $banks = MoneyBankLink::query()->followed()->pluck('provider', 'id');

        return MoneyTransaction::query()->real()->where('amount', '>=', self::MIN)->whereNull('claim')->whereIn('account_id', $accounts)
            ->whereDate('occurred_on', '>=', today()->subDays($days))->whereDate('occurred_on', '<=', today())
            ->with(['account', 'category'])->latest('occurred_on')->latest('id')->get()
            ->reject(fn (MoneyTransaction $t) => isset($own[$t->id]) || Str::contains(Str::lower($t->category?->name ?? ''), 'remboursement')
                // Versement de myPOS sur Qonto : les ventes ont déjà été comptées sur myPOS.
                || ($t->bank_link_id !== null && Str::contains(Str::lower($t->label), $banks->reject($banks[$t->bank_link_id] ?? null)->all())))
            ->values();
    }

    /**
     * Les conseils donnés, le plus récent d'abord. Une rentrée supprimée ou devenue un virement
     * entre ses comptes n'y est plus.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function history(): Collection
    {
        return collect((array) $this->settings->get(self::HISTORY, []))
            ->filter(fn ($plan) => (int) MoneyTransaction::query()->real()->whereKey($plan['ids'])->sum('amount') === $plan['amount'])
            ->values();
    }

    /**
     * Le conseil du moment : une rentrée toute neuve (la notification attend le matin), sinon le
     * dernier donné, sinon la dernière rentrée du mois. null : rien reçu.
     *
     * @return array<string, mixed>|null
     */
    public function latest(): ?array
    {
        $fresh = $this->fresh();
        if ($fresh->isNotEmpty()) {
            return $this->plan($fresh);
        }
        $last = $this->incomes(30)->take(1);
        $given = $this->history()->first();
        // Pas encore de conseil sur la dernière rentrée (reçue avant cette page, ou corrigée depuis).
        if ($last->isNotEmpty() && ($given === null || (! in_array($last[0]->id, $given['ids'], true) && $last[0]->occurred_on->toDateString() >= $given['on']))) {
            return $this->plan($last);
        }

        return $given;
    }

    /**
     * Que faire de cet argent. Les parts s'additionnent au centime.
     *
     * @param  Collection<int, MoneyTransaction>  $incomes
     * @return array{ids: list<int>, amount: int, on: string, label: string, account: string, pay: int, perso: int, why: ?string, parts: list<array{key: string, label: string, amount: int, text: string}>}
     */
    public function plan(Collection $incomes): array
    {
        $report = $this->advisor->report();
        [$f, $pay] = [$report['figures'], $report['pay']];
        $total = (int) $incomes->sum('amount');
        // Un compte mixte est la poche perso, comme pour le conseiller.
        $pro = (int) $incomes->filter(fn (MoneyTransaction $t) => $t->account->scope === 'pro' && ! $t->account->mixed)->sum('amount');
        $perso = $total - $pro;
        $toPay = $pay === null ? 0 : min($pro, $pay['amount']);
        $parts = [];
        $why = null;

        if ($pro > $toPay) {
            [$text, $why] = $this->proReason($f, $pay, $toPay);
            $parts[] = $this->part('pro', 'À garder sur le compte pro', $pro - $toPay, $text);
        } elseif ($toPay > 0) {
            $why = $pay['on_minimum'] ? 'c\'est ce qu\'il vous faut pour vivre ce mois-ci' : 'le compte pro a déjà assez d\'avance';
        }
        if ($perso + $toPay > 0) {
            array_push($parts, ...($f['spend'] > 0 ? $this->persoParts($f, $pay, $perso + $toPay, $perso) : $this->unknownParts($perso + $toPay)));
        }
        $first = $incomes->first();

        return [
            'ids' => $incomes->pluck('id')->all(),
            'amount' => $total,
            'on' => $first->occurred_on->toDateString(),
            'label' => $incomes->count() > 1 ? $incomes->count().' rentrées' : $first->label,
            'account' => $incomes->map(fn (MoneyTransaction $t) => $t->account->name)->unique()->implode(', '),
            'pay' => $toPay,
            'perso' => $perso,
            'why' => $why,
            'parts' => $parts,
        ];
    }

    /** @return array{0: string, 1: string} explication, et raison courte */
    private function proReason(array $f, ?array $pay, int $toPay): array
    {
        if ($pay === null) {
            return ['Pour savoir combien vous verser, il me faut vos dépenses perso : mettez un relevé de votre compte perso ou notez vos dépenses.', 'il me manque vos dépenses perso pour savoir combien vous verser'];
        }
        $after = $pay['cash'] - $toPay;
        $until = today()->addDays(30);
        $bills = $this->bills('pro', $until);
        $text = match (true) {
            $pay['keep'] > 0 && $after < $pay['keep'] => 'Votre activité a besoin de '.$this->m($pay['keep']).' d\'avance ('.($pay['keep_months'] > 1 ? $pay['keep_months'].' mois' : 'un mois').' de dépenses pro'
                .($pay['keep_reason'] ? ', '.$pay['keep_reason'] : '').'). Le compte pro en aura '.$this->m(max(0, $after)).'.',
            $pay['keep'] > 0 => 'L\'avance pour l\'activité ('.$this->m($pay['keep']).') est faite. Le surplus paiera votre fixe pendant les mois creux.',
            default => 'De quoi payer le matériel des prochains chantiers, et votre fixe pendant les mois creux.',
        };
        if ($bills > 0) {
            $text .= ' Dépenses fixes pro d\'ici le '.$until->format('d/m').' : '.$this->m($bills).'.';
        }

        return [$text, $pay['paid'] >= $pay['target'] ? 'vous vous êtes déjà versé votre fixe du mois' : 'l\'avance pour votre activité passe d\'abord'];
    }

    /** L'argent perso, dans l'ordre : découvert, un mois de vie, épargne de précaution, objectifs, puis libre. */
    private function persoParts(array $f, ?array $pay, int $money, int $received): array
    {
        $before = $f['current'] - $received;
        $parts = [];
        $rest = $money;
        $take = function (string $key, string $label, int $amount, string $text) use (&$parts, &$rest) {
            $amount = min($rest, max(0, $amount));
            // Un reste de moins de 10 € ne fait pas une part à lui seul.
            $amount = $rest - $amount < 1000 ? $rest : $amount;
            if ($amount > 0) {
                $parts[] = $this->part($key, $label, $amount, $text);
                $rest -= $amount;
            }
        };

        if ($before < 0) {
            $take('overdraft', 'Combler le découvert', -$before, 'Vos comptes courants étaient à '.$this->m($before).' : ça passe avant tout le reste, les agios coûtent cher.');
        }

        $goalMonths = $this->profile->safetyMonths();
        $missing = max(0, $f['spend'] * $goalMonths - $f['liquid']);
        $living = self::ceil(max(0, $f['spend'] - max(0, $before)));
        // Se payer en premier : un peu d'épargne même quand tout sert à vivre, sauf si le mois ne passe déjà pas.
        $first = intdiv(intdiv($rest * MoneyAdvisorService::SAVING_MIN, 100), 1000) * 1000;
        if ($missing === 0 || $before < 0 || $f['saved'] < 0 || ($pay['short'] ?? 0) > 0) {
            $first = 0;
        }
        $kept = min($living, max(0, $rest - $first));
        $until = today()->addDays(30);
        $bills = $this->bills('perso', $until);
        $lacking = $living - $kept;
        $take('living', 'Pour vivre un mois', $kept, 'Vous dépensez '.$this->m($f['spend']).' par mois en moyenne'
            .($before >= 1000 ? ', et il y avait déjà '.$this->m($before).' sur vos comptes' : '').'.'
            .($bills > 0 ? ' Dépenses fixes d\'ici le '.$until->format('d/m').' : '.$this->m($bills).'.' : '')
            .($lacking >= 1000 ? ' Il manquera encore '.$this->m($lacking).' : gardez les envies pour la prochaine rentrée.' : ''));

        $take('safety', 'Épargne de précaution', $missing, 'Vous avez '.self::months($f['liquid'] / $f['spend']).' de dépenses de côté, l\'objectif est '.$goalMonths.' mois. Virez-le sur le livret aujourd\'hui : ce qui part tout de suite ne se dépense pas.');

        foreach (MoneyGoal::query()->whereNull('archived_at')->with('account')->get()->filter(fn (MoneyGoal $g) => $g->isSaving()) as $goal) {
            $state = $this->stats->goal($goal);
            if (($needed = $state['needed_monthly'] ?? 0) > 0 && ! ($state['on_track'] ?? false)) {
                $take('goal', 'Objectif « '.$goal->name.' »', self::ceil($needed), 'Il faut '.$this->m($needed).' par mois pour y arriver le '.$goal->deadline->format('d/m/Y').'.');
            }
        }
        $take('free', 'Pour vous', $rest, 'Le mois et l\'épargne de précaution sont couverts : un projet, un placement ou un plaisir, sans culpabiliser.');

        return $parts;
    }

    /** Dépenses perso encore inconnues : la règle 50 / 30 / 20, en attendant. */
    private function unknownParts(int $money): array
    {
        $safety = intdiv($money, 5);
        $free = intdiv($money * 3, 10);

        return [
            $this->part('living', 'L\'essentiel', $money - $safety - $free, 'Logement, courses, énergie, voiture : la moitié de ce qui rentre.'),
            $this->part('safety', 'Épargne de précaution', $safety, 'À virer tout de suite sur un livret. Je serai plus précis quand je connaîtrai vos dépenses.'),
            $this->part('free', 'Vos envies', $free, 'Restaurants, loisirs, shopping : 30 % au plus.'),
        ];
    }

    /** Dépenses fixes à venir d'une poche (un compte mixte est perso). */
    private function bills(string $scope, Carbon $until): int
    {
        return (int) -$this->stats->upcoming($until)->pluck('recurring')
            ->filter(fn ($r) => ! $r->isTransfer() && $r->amount < 0 && $r->account && ($r->account->scope === 'pro' && ! $r->account->mixed ? 'pro' : 'perso') === $scope)
            ->sum('amount');
    }

    /**
     * Le conseil en une phrase : « Gardez 1 100 € sur le compte pro et versez-vous 900 €, dont 200 € à mettre de côté. »
     * $format écrit un montant (en euros, ou en part du total pour l'écran verrouillé).
     *
     * @param  \Closure(int): string  $format
     */
    public static function sentence(array $plan, \Closure $format): string
    {
        $sums = collect($plan['parts'])->groupBy('key')->map(fn ($parts) => (int) $parts->sum('amount'));
        $write = fn (int $amount) => $amount === $plan['amount'] ? 'tout' : $format($amount);
        $saved = $sums->get('safety', 0) + $sums->get('goal', 0);
        if ($plan['pay'] === 0 && $sums->get('pro', 0) === $plan['amount']) {
            return 'Gardez tout sur le compte pro : '.$plan['why'].'.';
        }
        if ($sums->get('free', 0) === $plan['amount']) {
            return 'Le mois et votre épargne sont couverts : cet argent est libre.';
        }

        $steps = [];
        if ($sums->get('pro', 0) > 0) {
            $steps[] = 'gardez '.$format($sums['pro']).' sur le compte pro';
        }
        if ($plan['pay'] > 0) {
            $steps[] = 'versez-vous '.$write($plan['pay']).match (true) {
                $saved === 0 || $plan['perso'] > 0 => '',
                $saved === $plan['pay'] => ' pour le mettre de côté',
                default => ', dont '.$format($saved).' à mettre de côté',
            };
        }
        if ($plan['perso'] > 0) {
            if ($sums->get('overdraft', 0) > 0) {
                $steps[] = 'comblez le découvert avec '.$write($sums['overdraft']);
            }
            if ($saved > 0) {
                $steps[] = 'mettez '.$write($saved).' de côté';
            }
            if ($sums->get('living', 0) > 0) {
                $steps[] = 'gardez '.$write($sums['living']).' pour vivre ce mois-ci';
            }
            if ($sums->get('free', 0) > 0) {
                $steps[] = 'utilisez librement '.$format($sums['free']);
            }
        }

        return Str::ucfirst(collect($steps)->join(', ', ' et ')).($plan['pay'] === $plan['amount'] ? ' : '.$plan['why'] : '').'.';
    }

    /** Texte de la notification : le conseil, puis où part l'argent. Sans montant, sauf réglage contraire. */
    private function message(array $plan): string
    {
        $amounts = (bool) $this->settings->get('argent.push_amounts', false);
        $plain = fn (int $cents) => str_replace(["\u{202F}", "\u{00A0}"], ' ', Money::rounded($cents));
        $share = fn (int $part, int $of) => max(1, (int) round($part * 100 / max(1, $of))).' %';
        $text = ($amounts ? '+'.$plain($plan['amount']).' ('.$plan['label'].'). ' : '')
            .self::sentence($plan, $amounts ? $plain : fn (int $cents) => $share($cents, $plan['amount']));

        $spent = $this->spending->summary('all', today()->subDays(29), today());
        $top = $spent['items']->whereNotNull('id')->take(3)
            ->map(fn ($item) => MoneyTrendService::lower(Str::before($item['name'], ',')).' '.($amounts ? $plain($item['amount']) : $share($item['amount'], $spent['total'])));

        return $text.($top->isEmpty() ? '' : ' Vos dépenses sur 30 jours : '.$top->implode(', ').'.');
    }

    /** @return array{key: string, label: string, amount: int, text: string} texte : HTML déjà échappé */
    private function part(string $key, string $label, int $amount, string $text): array
    {
        return compact('key', 'label', 'amount', 'text');
    }

    private function m(int $cents): string
    {
        return '<span class="m-amt">'.e(Money::rounded($cents)).'</span>';
    }

    private static function ceil(int $cents): int
    {
        return (int) (ceil($cents / 1000) * 1000);
    }

    private static function months(float $months): string
    {
        return number_format($months, $months >= 9.95 || $months < 0.05 ? 0 : 1, ',', ' ').' mois';
    }
}
