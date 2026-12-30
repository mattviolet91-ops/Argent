<?php

namespace App\Services;

use App\Http\Controllers\ClassifyController;
use App\Models\MoneyAccount;
use App\Models\MoneyBankLink;
use App\Models\MoneyCategory;
use App\Models\MoneyCredit;
use App\Models\MoneyGoal;
use App\Models\MoneyPerson;
use App\Models\MoneyRecurring;
use App\Models\MoneyTransaction;
use App\Services\Concerns\AdvisesFromAnswers;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Le conseiller : un bilan de santé financière noté sur 100 et des conseils chiffrés,
 * classés par urgence, à partir des chiffres de l'app (les 3 derniers mois complets).
 * Les règles sont celles d'un conseiller pour un artisan : épargne de précaution de
 * 6 mois, se verser un revenu fixe quand les rentrées varient, endettement sous 35 %…
 *
 * Les textes des conseils sont du HTML : tout ce qui vient des données est échappé, et
 * les montants sont dans des <span class="m-amt"> (floutés en mode discret).
 */
class MoneyAdvisorService
{
    use AdvisesFromAnswers;

    /** En dessous : l'épargne de précaution est trop mince (l'objectif dépend du profil). */
    public const SAFETY_MIN_MONTHS = 3;

    /** Trésorerie pro conseillée, en mois de dépenses pro. */
    public const PRO_CUSHION_MONTHS = 2;

    /** Taux d'épargne : minimum, et bon niveau (en % de ce qui arrive). */
    public const SAVING_MIN = 10;

    public const SAVING_GOOD = 20;

    /** Endettement (mensualités / revenus) : à surveiller, et maximum des banques. */
    public const DEBT_WATCH = 25;

    public const DEBT_MAX = 35;

    /**
     * Micro-entreprise, seuils 2026 (service-public.fr ; revus tous les 3 ans) : franchise de
     * TVA (année d'avant / dépassement immédiat), plafond du régime, compte bancaire dédié.
     */
    public const VAT_SERVICES = 3750000;

    public const VAT_SERVICES_MAX = 4125000;

    public const VAT_MIXED = 8500000;

    public const VAT_MIXED_MAX = 9350000;

    public const MICRO_SERVICES = 8360000;

    public const MICRO_MIXED = 20310000;

    public const DEDICATED_ACCOUNT = 1000000;

    /** Catégories « essentielles » et « envies » (règle 50 / 30 / 20), d'après leur nom. */
    private const NEEDS = ['logement', 'loyer', 'credit', 'courses', 'aliment', 'supermarche', 'energie', 'eau', 'electric', 'gaz', 'assurance',
        'sante', 'mutuelle', 'pharmacie', 'medecin', 'telephone', 'internet', 'voiture', 'carburant', 'peage', 'transport', 'enfant',
        'famille', 'ecole', 'creche', 'frais bancaires', 'impot', 'urssaf', 'charges', 'taxe'];

    private const WANTS = ['restaurant', 'sortie', 'loisir', 'vacance', 'voyage', 'shopping', 'vetement', 'cadeau', 'abonnement', 'sport',
        'jeu', 'bar', 'cinema', 'beaute'];

    /** Comptes d'épargne disponible tout de suite (pas l'assurance-vie, la bourse, la retraite…). */
    private const LIQUID_KINDS = ['epargne'];

    /** Placements à long terme. */
    private const INVESTMENT_KINDS = ['assurance_vie', 'bourse', 'crypto', 'retraite', 'pel'];

    /** Rang d'un conseil ; +2 s'il répond à la priorité dite par la personne (jamais devant une urgence). */
    private const LEVELS = ['danger' => 9, 'warning' => 4, 'info' => 2, 'success' => 0];

    /** @var array<string, mixed>|null */
    private ?array $report = null;

    public function __construct(
        private readonly MoneyStatsService $stats,
        private readonly MoneyForecastService $forecast,
        private readonly MoneyTrendService $trends,
        private readonly MoneySubscriptionService $subscriptions,
        private readonly Settings $settings,
        private readonly AdvisorProfile $profile,
        private readonly AdvisorMemory $memory,
        private readonly MoneyOwnTransfers $transfers,
    ) {}

    /** @var list<int> lignes de virements entre ses comptes, jamais comptées comme gagné ou dépensé */
    private array $ignored = [];

    /** @var list<int> opérations exceptionnelles, mises à part des moyennes */
    private array $exceptional = [];

    /**
     * Le bilan : note, piliers, conseils (les plus urgents d'abord), points forts et chiffres clés.
     *
     * @return array{enough: bool, months: int, from: Carbon, to: Carbon, score: ?int, grade: ?array{0: string, 1: string}, pillars: list<array<string, mixed>>, advice: Collection<int, array<string, mixed>>, plan: Collection<int, array<string, mixed>>, strengths: Collection<int, array<string, mixed>>, figures: array<string, mixed>}
     */
    public function report(): array
    {
        if ($this->report !== null) {
            return $this->report;
        }

        $this->ignored = $this->transfers->pairs()->flatMap(fn ($p) => [$p['out'], $p['in']])->all();
        $this->exceptional = array_map('intval', $this->memory->get('exceptional'));

        // Les 3 derniers mois complets (le mois en cours n'est pas fini).
        $to = today()->startOfMonth()->subDay();
        $from = $to->copy()->subMonthsNoOverflow(2)->startOfMonth();
        $months = $this->monthsWithData($from, $to);
        if ($months === 0) {
            // Pas encore un mois complet : les 30 derniers jours.
            [$from, $to] = [today()->subDays(29), today()];
            $months = MoneyTransaction::query()->real()->betweenDates($from, $to)->exists() ? 1 : 0;
        }

        $f = $this->figures($from, $to, max(1, $months));
        $advice = collect();
        $pillars = [];
        if ($months > 0) {
            $pillars[] = $this->safety($f, $advice);
            $pillars[] = $this->savingRate($f, $advice);
            $pillars[] = $this->debt($f, $advice);
            $pillars[] = $this->cashflow($advice);
            $pillars[] = $this->spending($f, $from, $to, $advice);
            $this->microEntrepreneur($f, $advice);
            $pillars[] = $this->pro($f, $advice);
            $this->work($f, $advice);
            $this->seasonal($f, $advice);
            $this->toCancel($advice);
            $this->subscriptionsAdvice($advice);
            $this->contracts($f, $advice);
            $this->bigExpense($f, $advice);
            $this->yearlyBills($advice);
            $this->idleMoney($f, $advice);
            $this->investments($f, $advice);
            $this->goalsAdvice($advice);
            $this->projects($f, $advice);
        }
        $this->decennial($advice);
        $this->protection($f, $advice);
        $this->housekeeping($f, $advice);

        $pillars = array_values(array_filter($pillars));
        $scored = array_filter($pillars, fn ($p) => $p['score'] !== null);
        $weight = array_sum(array_column($scored, 'weight'));
        $score = $weight > 0 ? (int) round(array_sum(array_map(fn ($p) => $p['score'] * $p['weight'], $scored)) / $weight) : null;
        // Une urgence empêche la meilleure note ; moins de 3 mois d'épargne de précaution, c'est fragile.
        if ($score !== null && $advice->contains('level', 'danger')) {
            $score = min($score, 74);
        }
        $safety = collect($pillars)->firstWhere('key', 'safety');
        if ($score !== null && $safety && $safety['covered'] < self::SAFETY_MIN_MONTHS) {
            $score = min($score, 59);
        }

        $advice = $advice->map(fn ($item) => $item + ['priority' => $item['level'] !== 'success' && $this->isPriority($item['key'])]);
        $rank = fn ($item) => self::LEVELS[$item['level']] + ($item['priority'] && $item['level'] !== 'danger' ? 2 : 0);
        $advice = $advice->sortBy([
            fn ($a, $b) => $rank($b) <=> $rank($a),
            fn ($a, $b) => $b['priority'] <=> $a['priority'],
            fn ($a, $b) => ($b['gain'] ?? 0) <=> ($a['gain'] ?? 0),
        ])->values();

        // Conseils faits ou remis à plus tard : cachés un temps, puis de retour s'ils sont toujours d'actualité.
        $advice = $advice->map(fn ($item) => $item + ['followed' => $item['level'] === 'success' ? null : $this->memory->followed($item['key'])]);
        $aside = $advice->filter(fn ($item) => $item['followed'] !== null && $item['followed']['hidden'])->values();
        $advice = $advice->reject(fn ($item) => $item['followed'] !== null && $item['followed']['hidden'])->values();

        return $this->report = [
            'enough' => $months > 0,
            'months' => $months,
            'from' => $from,
            'to' => $to,
            'score' => $score,
            'grade' => $score === null ? null : self::grade($score),
            'pillars' => $pillars,
            'advice' => $advice->where('level', '!=', 'success')->values(),
            'plan' => $advice->where('level', '!=', 'success')->take(3)->values(),
            'strengths' => $advice->where('level', 'success')->values(),
            'aside' => $aside,
            'pay' => $months > 0 ? $this->payAdvice($f) : null,
            'exceptional' => MoneyTransaction::query()->whereKey($this->exceptional)->betweenDates($from, today())->latest('occurred_on')->get(['id', 'label', 'amount', 'occurred_on']),
            'figures' => $f,
            'pro_months' => $this->proMonths(),
            'low_months_seen' => $this->suggestedLowMonths(),
            'profile' => ['answered' => $this->profile->answered(), 'summary' => $this->profile->summary(), 'progress' => $this->profile->progress()],
        ];
    }

    /** @return array{0: string, 1: string} libellé, classe (success, info, warning, danger) */
    public static function grade(int $score): array
    {
        return match (true) {
            $score >= 80 => ['Très bonne santé financière', 'success'],
            $score >= 60 => ['Bonne santé, à consolider', 'info'],
            $score >= 40 => ['Situation fragile', 'warning'],
            default => ['Situation à redresser', 'danger'],
        };
    }

    // ---- Chiffres ----

    /** Nombre de mois (sur la période) où il y a eu des mouvements. */
    private function monthsWithData(Carbon $from, Carbon $to): int
    {
        return MoneyTransaction::query()->real()->betweenDates($from, $to)->toBase()
            ->selectRaw('SUBSTR(occurred_on, 1, 7) as ym')->distinct()->pluck('ym')->count();
    }

    /**
     * Les chiffres dont le conseiller a besoin, en moyenne par mois quand c'est un flux.
     *
     * @return array<string, mixed>
     */
    private function figures(Carbon $from, Carbon $to, int $months): array
    {
        $perso = $this->totals('perso', $from, $to);
        $pro = $this->totals('pro', $from, $to);

        $accounts = $this->stats->accounts();
        $goalAccounts = MoneyGoal::query()->whereNull('archived_at')->whereNotNull('account_id')->pluck('account_id')->all();
        // Un compte mixte est la poche perso : ce que l'activité y laisse sert à vivre.
        $proAccounts = $accounts->filter(fn (MoneyAccount $a) => $a->scope === 'pro' && ! $a->mixed && in_array($a->group(), ['courant', 'epargne'], true));
        $persoAccounts = $accounts->filter(fn (MoneyAccount $a) => $a->scope === 'perso' || $a->mixed);
        $pay = $this->paidFromPro($from, $to);
        $hasPro = $proAccounts->contains(fn (MoneyAccount $a) => (int) $a->current_balance !== 0)
            || MoneyTransaction::query()->whereIn('account_id', $proAccounts->pluck('id'))->exists();

        $liquid = (int) $persoAccounts->filter(fn (MoneyAccount $a) => in_array($a->kind, self::LIQUID_KINDS, true) && ! in_array($a->id, $goalAccounts, true))->sum('current_balance')
            + $this->profile->outsideSavings();
        $current = (int) $persoAccounts->filter(fn (MoneyAccount $a) => $a->group() === 'courant')->sum('current_balance');
        $investments = $persoAccounts->filter(fn (MoneyAccount $a) => in_array($a->kind, self::INVESTMENT_KINDS, true));

        $credits = MoneyCredit::query()->whereNull('archived_at')->with('account')->get()->filter(fn (MoneyCredit $c) => $c->remaining() > 0);
        $persoCredits = $credits->filter(fn (MoneyCredit $c) => ($c->account?->scope ?? 'perso') === 'perso');

        $inflow = intdiv($perso['income'] + max(0, $pay), $months);

        return [
            'months' => $months,
            'inflow' => $inflow,
            'spend' => intdiv($perso['expense'], $months),
            'saved' => $inflow - intdiv($perso['expense'], $months),
            'pro_income' => intdiv($pro['income'], $months),
            'pro_expense' => intdiv($pro['expense'], $months),
            'pay' => intdiv($pay, $months),
            'liquid' => $liquid,
            'current' => $current,
            // null : pas de compte réservé à l'activité, la trésorerie pro ne se distingue pas.
            'pro_cash' => $hasPro ? (int) $proAccounts->sum('current_balance') : null,
            'investments' => $investments,
            'credits' => $persoCredits,
            // Crédits suivis dans l'app, plus les mensualités dites au conseiller.
            'credit_monthly' => (int) $persoCredits->sum(fn (MoneyCredit $c) => $c->monthly + $c->insurance) + max(0, (int) $this->profile->get('other_credits', 0)),
        ] + $this->byKind($from, $to, $months);
    }

    /**
     * Où part l'argent perso, par mois : l'essentiel, les contrats à comparer (assurances,
     * énergie, téléphone) et chaque poste « envies », du plus gros au plus petit.
     *
     * @return array{needs: int, contracts: int, wants: list<array{id: int, name: string, monthly: int, budget: bool}>}
     */
    private function byKind(Carbon $from, Carbon $to, int $months): array
    {
        $totals = $this->real('perso', $from, $to)->where('amount', '<', 0)->whereNotNull('category_id')->toBase()
            ->groupBy('category_id')->selectRaw('category_id, SUM(-amount) as total')->pluck('total', 'category_id');
        $rows = MoneyCategory::query()->whereKey($totals->keys())->get()
            ->map(fn (MoneyCategory $c) => ['id' => $c->id, 'name' => $c->name, 'monthly' => intdiv((int) $totals[$c->id], $months), 'budget' => $c->monthly_budget > 0]);

        return [
            'needs' => (int) $rows->filter(fn ($r) => self::kindOf($r['name']) === 'needs')->sum('monthly'),
            'contracts' => (int) $rows->filter(fn ($r) => preg_match('/assurance|mutuelle|energie|electric|telephone|internet/', self::plain($r['name'])))->sum('monthly'),
            'wants' => $rows->filter(fn ($r) => self::kindOf($r['name']) === 'wants')->sortByDesc('monthly')->values()->all(),
        ];
    }

    /** Mouvements réels d'une vue sur une période, sans les virements entre ses comptes ni (pour les moyennes) l'exceptionnel. */
    private function real(string $scope, Carbon $from, Carbon $to, bool $average = true): Builder
    {
        return MoneyTransaction::query()->real()->inScope($scope)->betweenDates($from, $to)
            ->whereNotIn('money_transactions.id', $average ? [...$this->ignored, ...$this->exceptional] : $this->ignored);
    }

    /** @return array{income: int, expense: int} */
    private function totals(string $scope, Carbon $from, Carbon $to, bool $average = true): array
    {
        $row = $this->real($scope, $from, $to, $average)->toBase()
            ->selectRaw('COALESCE(SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END), 0) as income, COALESCE(SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END), 0) as expense')->first();

        return ['income' => (int) $row->income, 'expense' => (int) $row->expense];
    }

    /**
     * Entrées et sorties pro des 12 derniers mois complets, du plus ancien au plus récent.
     *
     * @return list<array{month: int, income: int, expense: int, net: int}>
     */
    private function proMonths(): array
    {
        $start = today()->startOfMonth()->subMonthsNoOverflow(12);
        $rows = $this->real('pro', $start, today()->startOfMonth()->subDay(), false)->toBase()->groupBy('ym')
            ->selectRaw('SUBSTR(occurred_on, 1, 7) as ym, SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) as income, SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END) as expense')->get()->keyBy('ym');
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $month = $start->copy()->addMonthsNoOverflow($i);
            $row = $rows->get($month->format('Y-m'));
            [$income, $expense] = [(int) ($row->income ?? 0), (int) ($row->expense ?? 0)];
            $months[] = ['month' => (int) $month->month, 'income' => $income, 'expense' => $expense, 'net' => $income - $expense];
        }

        return $months;
    }

    /**
     * Ce que l'activité vous a laissé pour vivre : virements du compte pro vers vos comptes
     * perso (moins l'inverse), gain de l'activité sur un compte mixte, et dépenses perso
     * payées directement par le compte pro.
     */
    private function paidFromPro(Carbon $from, Carbon $to): int
    {
        $pro = MoneyAccount::query()->where('scope', 'pro')->where('mixed', false)->pluck('id')->all();
        $net = fn (iterable $moves) => collect($moves)->sum(fn ($m) => (in_array($m['to'], $pro, true) ? 0 : 1) === (in_array($m['from'], $pro, true) ? 0 : 1)
            ? 0 : (in_array($m['from'], $pro, true) ? $m['amount'] : -$m['amount']));

        $linked = DB::table('money_transactions as t')
            ->join('money_transactions as o', function ($join) {
                $join->on('o.transfer_key', '=', 't.transfer_key')->whereColumn('o.id', '!=', 't.id');
            })
            ->where('t.kind', 'transfer')->where('t.amount', '>', 0)
            ->whereDate('t.occurred_on', '>=', $from)->whereDate('t.occurred_on', '<=', $to)
            ->get(['o.account_id as from', 't.account_id as to', 't.amount'])
            ->map(fn ($r) => ['from' => (int) $r->from, 'to' => (int) $r->to, 'amount' => (int) $r->amount]);
        $spotted = $this->transfers->pairs()->filter(fn ($p) => $p['date'] >= $from->toDateString() && $p['date'] <= $to->toDateString());

        $mixed = (int) $this->real('pro', $from, $to)->whereNotIn('account_id', $pro)->sum('amount');
        $direct = (int) -$this->real('perso', $from, $to)->whereIn('account_id', $pro)->where('amount', '<', 0)->sum('amount');

        return (int) $net($linked) + (int) $net($spotted) + $mixed + $direct;
    }

    /**
     * Combien se verser ce mois-ci : le fixe conseillé (dépenses perso + 10 %), sans entamer
     * un mois de dépenses pro d'avance (2 si le carnet est court ou si les clients paient tard),
     * mais au moins le minimum pour vivre. null sans compte réservé à l'activité.
     *
     * @return array{cash: int, keep: int, keep_months: int, keep_reason: ?string, available: int, target: int, paid: int, amount: int, months: int, minimum: int, on_minimum: bool, short: int}|null
     */
    private function payAdvice(array $f): ?array
    {
        if ($f['pro_cash'] === null || $f['spend'] <= 0) {
            return null;
        }
        // Un deuxième mois d'avance quand l'argent peut tarder.
        $reason = $this->profile->get('workload') === 'weeks' ? 'carnet court' : ($this->profile->get('clients_pay') === 'late' ? 'clients qui paient tard' : null);
        $keepMonths = $reason !== null ? 2 : 1;
        $keep = $f['pro_expense'] * $keepMonths;
        $available = max(0, $f['pro_cash'] - $keep);
        $target = self::roundUp($f['spend'] * 1.1, 10000);
        $paid = max(0, $this->paidFromPro(today()->startOfMonth(), today()));
        $amount = min(max(0, $target - $paid), $available);
        // Le minimum pour vivre passe avant le deuxième mois d'avance, jamais avant le premier.
        $minimum = min((int) $this->profile->get('minimum', 0), $target);
        $needed = max(0, $minimum - $paid);
        $onMinimum = $amount < $needed && min($needed, $f['pro_cash'] - $f['pro_expense']) > $amount;
        if ($onMinimum) {
            $amount = min($needed, $f['pro_cash'] - $f['pro_expense']);
        }
        $amount = (int) (floor($amount / 1000) * 1000);

        return [
            'cash' => $f['pro_cash'], 'keep' => $keep, 'keep_months' => $keepMonths, 'keep_reason' => $reason, 'available' => $available, 'target' => $target, 'paid' => $paid,
            'amount' => $amount, 'minimum' => $minimum, 'on_minimum' => $onMinimum,
            // Ce qui manque pour atteindre le minimum (à prendre sur l'épargne).
            'short' => $needed - $amount >= 1000 ? $needed - $amount : 0,
            // Combien de mois de ce fixe le compte pro peut payer sans nouvelle rentrée.
            'months' => intdiv($available, max(1, $target)),
        ];
    }

    // ---- Piliers ----

    /** Épargne de précaution : de quoi tenir plusieurs mois sans rentrée (chantier annulé, arrêt maladie…). */
    private function safety(array $f, Collection $advice): ?array
    {
        if ($f['spend'] <= 0) {
            return null;
        }
        $goal = $this->profile->safetyMonths();
        $target = $f['spend'] * $goal;
        $covered = $f['liquid'] / $f['spend'];
        $missing = max(0, $target - $f['liquid']);
        $score = (int) round(min(100, $covered / $goal * 100));
        $summary = $this->months($covered).' de dépenses de côté';
        $url = route('accounts.index');
        $outside = $this->profile->outsideSavings() > 0 ? ' (dont '.$this->m($this->profile->outsideSavings()).' hors de l\'app)' : '';

        if ($covered >= $goal) {
            $this->add($advice, 'safety', 'success', 'Épargne de précaution complète',
                'Votre épargne disponible couvre '.$this->months($covered).' de dépenses perso ('.$this->m($f['liquid']).$outside.') : c\'est le matelas conseillé ('.$this->safetyReason().').',
                'Un imprévu (chantier annulé, arrêt maladie, panne du camion) ne vous mettra pas en difficulté.', null, null, $url, 'Comptes');
        } else {
            // Ce qui est réaliste chaque mois : ce qui reste déjà, ou au moins 10 % de ce qui arrive.
            $monthly = self::roundUp(max(5000, $f['saved'] > 0 ? $f['saved'] : $f['inflow'] * self::SAVING_MIN / 100));
            $this->add($advice, 'safety', $covered < self::SAFETY_MIN_MONTHS ? 'danger' : 'warning',
                'Épargne de précaution : '.$this->months($covered).' sur '.$goal,
                'Vous avez '.$this->m($f['liquid']).' d\'épargne disponible'.$outside.', soit '.$this->months($covered).' de vos dépenses perso ('.$this->m($f['spend']).' par mois). '
                    .'L\'objectif ('.$this->safetyReason().') : '.$this->m($target).'. Il manque '.$this->m($missing).'.'.$this->onMinimum($f),
                'Vos rentrées dépendent des chantiers : sans réserve, un mois creux ou un client qui paie en retard se finit au découvert. C\'est la première chose à construire, avant tout placement.',
                ($f['saved'] <= 0 ? 'Ramenez d\'abord le mois à l\'équilibre, puis programmez un virement automatique de '
                    : ($this->automaticSaving() ? 'Portez votre virement automatique vers le livret à ' : 'Programmez un virement automatique de ')).$this->m($monthly).' par mois, juste après vos rentrées : objectif atteint en '.$this->duration((int) ceil($missing / $monthly)).'.',
                null, $url, 'Comptes');
        }

        return ['key' => 'safety', 'label' => 'Épargne de précaution', 'weight' => 25, 'score' => $score, 'summary' => $summary, 'covered' => $covered];
    }

    /** Taux d'épargne : la part de ce qui arrive qui reste à la fin du mois. */
    private function savingRate(array $f, Collection $advice): ?array
    {
        if ($f['inflow'] <= 0) {
            if ($f['spend'] > 0) {
                $this->add($advice, 'saving', 'warning', 'Aucune rentrée perso enregistrée',
                    'Ces derniers mois, l\'app voit '.$this->m($f['spend']).' de dépenses perso par mois mais aucune rentrée sur vos comptes perso.',
                    'Sans vos rentrées perso (ce que vous vous versez depuis le compte pro, salaire, aides), le conseiller ne peut pas calculer ce que vous mettez de côté.',
                    'Importez les relevés du compte perso, ou notez les virements du compte pro vers le compte perso.', null, route('import.create'), 'Mettre un relevé PDF');
            }

            return null;
        }
        $rate = (int) round($f['saved'] * 100 / $f['inflow']);
        $score = (int) max(0, min(100, round($rate / self::SAVING_GOOD * 100)));
        $summary = $rate.' % mis de côté';
        $auto = $this->automaticSaving();

        if ($rate < 0) {
            $this->add($advice, 'saving', 'danger', 'Vous dépensez plus que ce qui arrive',
                'En moyenne, '.$this->m($f['inflow']).' arrivent chaque mois sur vos comptes perso et '.$this->m($f['spend']).' en sortent : '.$this->m(-$f['saved']).' de trop par mois.',
                'Ce trou est comblé par l\'épargne ou le découvert ; à ce rythme, il coûte '.$this->m(-$f['saved'] * 12).' par an.',
                'Repérez 2 ou 3 postes à réduire (voir « Où part l\'argent » dans le Résumé) et fixez-leur un budget.', -$f['saved'] * 12, route('categories.index'), 'Budgets');
        } elseif ($rate < self::SAVING_MIN) {
            $target = self::roundUp($f['inflow'] * self::SAVING_MIN / 100);
            $this->add($advice, 'saving', 'warning', 'Vous mettez '.$rate.' % de côté',
                'Il reste en moyenne '.$this->m($f['saved']).' par mois sur '.$this->m($f['inflow']).' qui arrivent. Un conseiller vise au moins '.self::SAVING_MIN.' %, soit '.$this->m($target).' par mois.',
                'Épargner un peu chaque mois, même peu, compte plus que de gros versements de temps en temps : c\'est ce qui construit la réserve et les projets.',
                ($auto ? 'Augmentez votre virement automatique' : 'Mettez en place un virement automatique').' de '.$this->m($target).' par mois.',
                null, route('recurrings.index'), 'Fixes');
        } else {
            $this->add($advice, 'saving', 'success', 'Vous mettez '.$rate.' % de côté',
                $this->m($f['saved']).' restent en moyenne chaque mois sur '.$this->m($f['inflow']).' qui arrivent'.($rate >= self::SAVING_GOOD ? ' : excellent rythme.' : ' : c\'est bien, l\'idéal est '.self::SAVING_GOOD.' %.'),
                'Un bon taux d\'épargne est le meilleur indicateur de santé financière, devant le montant des revenus.', null, null, null, null);
        }
        // Se payer en premier : l'épargne part en début de mois, pas avec ce qui reste.
        $safetyDone = $f['spend'] > 0 && $f['liquid'] >= $f['spend'] * $this->profile->safetyMonths();
        if (! $auto && $rate >= 0 && $safetyDone) {
            $amount = self::roundUp(max(5000, min(max($f['saved'], 0), $f['inflow'] * self::SAVING_MIN / 100)));
            $this->add($advice, 'autosave', 'info', 'Payez-vous en premier',
                'Aucun virement automatique vers l\'épargne n\'est programmé. Mettez '.$this->m($amount).' de côté chaque mois, le jour où l\'argent arrive.',
                'Ce qui part en début de mois ne se dépense pas : c\'est la règle n° 1 des conseillers, et la plus efficace.',
                'Ajoutez un virement fixe vers votre livret dans « Fixes ».', null, route('recurrings.index'), 'Fixes');
        }

        return ['key' => 'saving', 'label' => 'Taux d\'épargne', 'weight' => 20, 'score' => $score, 'summary' => $summary];
    }

    /** Endettement : mensualités des crédits perso par rapport à ce qui arrive. */
    private function debt(array $f, Collection $advice): ?array
    {
        $credits = $f['credits'];
        if ($f['credit_monthly'] === 0 && $this->profile->get('housing') === 'owner_loan') {
            // Un crédit logement dit au conseiller, mais aucune mensualité connue : pas de fausse bonne nouvelle.
            $this->add($advice, 'debt', 'info', 'Votre crédit logement n\'est pas compté',
                'Vous m\'avez dit rembourser votre logement, mais je ne connais pas la mensualité : je ne peux pas calculer votre endettement.',
                'L\'endettement est la première chose que regarde une banque : au-delà de '.self::DEBT_MAX.' %, elle refuse en général un nouveau crédit.',
                'Ajoutez-le dans Crédits.', null, route('credits.index'), 'Crédits');

            return ['key' => 'debt', 'label' => 'Endettement', 'weight' => 15, 'score' => null, 'summary' => 'Crédit logement à ajouter'];
        }
        if ($f['credit_monthly'] === 0) {
            $sure = $this->profile->get('other_credits') === 0;
            $this->add($advice, 'debt', 'success', $sure ? 'Aucun crédit perso en cours' : 'Aucun crédit perso dans l\'app',
                $sure ? 'Pas de mensualité à rembourser : toute votre marge reste pour vous.' : 'Je ne vois aucune mensualité à rembourser. Si vous en avez une ailleurs, ajoutez-la dans Crédits.',
                'Sans dette, chaque euro mis de côté travaille pour vos projets.', null, null, null, null);

            return ['key' => 'debt', 'label' => 'Endettement', 'weight' => 15, 'score' => 100, 'summary' => $sure ? 'Aucun crédit perso' : 'Aucun crédit dans l\'app'];
        }
        $ratio = $f['inflow'] > 0 ? (int) round($f['credit_monthly'] * 100 / $f['inflow']) : null;
        $score = $ratio === null ? null : (int) max(0, min(100, round((50 - $ratio) / (50 - self::DEBT_WATCH) * 100)));
        $url = route('credits.index');

        if ($ratio !== null && $ratio > self::DEBT_MAX) {
            $this->add($advice, 'debt', 'danger', 'Endettement trop haut : '.$ratio.' %',
                'Vos mensualités de crédit ('.$this->m($f['credit_monthly']).') prennent '.$ratio.' % de ce qui arrive chaque mois. Les banques s\'arrêtent à '.self::DEBT_MAX.' %.',
                'Au-delà, le moindre imprévu déséquilibre le budget, et un nouveau crédit (camion, travaux) sera refusé.',
                'Pas de nouveau crédit ; demandez à votre banque si un rachat ou un allongement réduirait la mensualité.', null, $url, 'Crédits');
        } elseif ($ratio !== null && $ratio > self::DEBT_WATCH) {
            $this->add($advice, 'debt', 'warning', 'Endettement à surveiller : '.$ratio.' %',
                'Vos crédits coûtent '.$this->m($f['credit_monthly']).' par mois, '.$ratio.' % de ce qui arrive. Restez sous '.self::DEBT_MAX.' %.',
                'Il reste de la marge, mais un crédit de plus vous mettrait à la limite.',
                'Évitez un nouveau crédit tant qu\'un des actuels n\'est pas fini.', null, $url, 'Crédits');
        } elseif ($ratio !== null) {
            $this->add($advice, 'debt', 'success', 'Endettement raisonnable : '.$ratio.' %',
                'Vos mensualités ('.$this->m($f['credit_monthly']).') restent loin du maximum de '.self::DEBT_MAX.' %.',
                'Vous gardez une marge pour un projet (camion, travaux) si besoin.', null, null, null, null);
        }

        // Le crédit le plus cher : à rembourser en premier si l'épargne de précaution est faite.
        $expensive = $credits->sortByDesc('rate')->first();
        if ($expensive && $expensive->rate >= 400) {
            $interest = $expensive->remainingInterest();
            $done = $f['spend'] > 0 && $f['liquid'] >= $f['spend'] * $this->profile->safetyMonths();
            // Remboursement anticipé : à faire maintenant si l'épargne de précaution est là, sinon plus tard.
            $this->add($advice, 'expensive_credit', $done ? 'warning' : 'info',
                '« '.e($expensive->name).' » à '.number_format($expensive->rate / 100, 2, ',', ' ').' %',
                'C\'est votre crédit le plus cher : il vous coûtera encore '.$this->m($interest).' d\'intérêts. '
                    .($done ? 'Votre épargne de précaution est faite : un remboursement anticipé de ce crédit rapporte plus qu\'un livret.' : 'Une fois l\'épargne de précaution faite, remboursez-le en premier.'),
                'Rembourser un crédit à plus de 4 % est un placement sans risque qui rapporte plus que l\'épargne réglementée.',
                $done ? 'Demandez à votre banque le coût d\'un remboursement anticipé partiel.' : null, $interest, route('credits.show', $expensive), 'Voir le crédit');
        }

        return ['key' => 'debt', 'label' => 'Endettement', 'weight' => 15, 'score' => $score, 'summary' => $ratio === null ? 'Rentrées inconnues' : $ratio.' % des rentrées'];
    }

    /** Trésorerie à venir : un compte qui passera dans le rouge d'ici 45 jours. */
    private function cashflow(Collection $advice): array
    {
        $until = today()->addDays(45);
        $worst = 100;
        $problems = 0;
        foreach (MoneyAccount::query()->active()->ordered()->get()->filter(fn (MoneyAccount $a) => $a->group() === 'courant' && $a->kind !== 'titres_resto') as $account) {
            $start = $this->stats->balanceOf($account);
            $projection = $this->forecast->project($start, $this->forecast->events($account, $until), $until);
            if ($projection['min'] < 0) {
                $problems++;
                $worst = min($worst, 0);
                $this->add($advice, 'overdraft_'.$account->id, 'danger', '« '.e($account->name).' » à découvert le '.$projection['min_on']->format('d/m'),
                    'D\'après les dépenses fixes et prélèvements prévus, le compte descendra à '.$this->m($projection['min']).' le '.$projection['min_on']->format('d/m')
                        .($projection['min_label'] ? ' (après « '.e($projection['min_label']).' »)' : '').'.',
                    'Les agios et frais d\'incident coûtent cher, et la banque le voit. Mieux vaut anticiper que régulariser.',
                    'Prévoyez un virement de '.$this->m(self::roundUp(-$projection['min'] + 10000)).' avant le '.$projection['min_on']->format('d/m').', ou décalez une dépense.',
                    null, route('afford', ['compte' => $account->id]), 'Simuler');
            } elseif ($account->alert_below !== null && $projection['min'] < $account->alert_below) {
                $problems++;
                $worst = min($worst, 50);
                $this->add($advice, 'low_'.$account->id, 'warning', '« '.e($account->name).' » sous votre seuil le '.$projection['min_on']->format('d/m'),
                    'Le compte descendra à '.$this->m($projection['min']).', sous le seuil de '.$this->m($account->alert_below).' que vous avez fixé.',
                    'Le seuil sert justement à garder une marge pour les imprévus.', 'Gardez les grosses dépenses pour après le '.$projection['min_on']->format('d/m').'.', null, route('afford', ['compte' => $account->id]), 'Simuler');
            }
        }
        if ($problems === 0) {
            $this->add($advice, 'cashflow', 'success', 'Pas de découvert en vue',
                'Avec les dépenses fixes et les prélèvements prévus, aucun compte ne passe dans le rouge d\'ici le '.$until->format('d/m').'.', 'Une trésorerie sereine sur 6 semaines.', null, null, null, null);
        }

        // Frais bancaires (agios, commissions d'intervention) : de l'argent perdu.
        $fees = (int) -MoneyTransaction::query()->real()->where('amount', '<', 0)->whereDate('occurred_on', '>=', today()->subMonthsNoOverflow(3))
            ->whereIn('category_id', MoneyCategory::query()->get()->filter(fn ($c) => str_contains(self::plain($c->name), 'frais bancaires'))->pluck('id'))->sum('amount');
        if ($fees >= 3000) {
            $this->add($advice, 'fees', 'warning', $this->m($fees).' de frais bancaires en 3 mois',
                'Agios, commissions et frais de tenue de compte : '.$this->m($fees * 4).' par an à ce rythme.',
                'Ce sont des dépenses sans contrepartie : une petite réserve sur le compte courant évite les agios, et votre banque (ou une banque en ligne) peut souvent faire mieux.',
                'Comparez votre offre bancaire et demandez un geste sur les frais d\'incident.', $fees * 4, route('transactions.index', ['periode' => 'tout']), 'Mouvements');
        }

        return ['key' => 'cashflow', 'label' => 'Trésorerie à venir', 'weight' => 15, 'score' => $worst, 'summary' => $problems ? $problems.' compte'.($problems > 1 ? 's' : '').' en tension' : 'Pas de découvert en vue'];
    }

    /** Où part l'argent : règle 50 / 30 / 20, budgets dépassés, postes en hausse. */
    private function spending(array $f, Carbon $from, Carbon $to, Collection $advice): ?array
    {
        if ($f['spend'] <= 0) {
            return null;
        }
        $names = MoneyCategory::query()->pluck('name', 'id');
        $rows = $this->real('perso', $from, $to)->where('amount', '<', 0)->toBase()->groupBy('category_id')->selectRaw('category_id, SUM(-amount) as total')->get()
            ->map(fn ($r) => ['id' => $r->category_id, 'name' => $names[$r->category_id] ?? 'Sans catégorie', 'amount' => (int) $r->total])->sortByDesc('amount')->values();
        $total = (int) $rows->sum('amount');
        $split = ['needs' => 0, 'wants' => 0, 'other' => 0];
        foreach ($rows as $row) {
            $split[$row['id'] === null ? 'other' : self::kindOf($row['name'])] += $row['amount'];
        }
        // Parts de ce qui arrive sur la période (ou des dépenses, si elles dépassent).
        $base = max($f['inflow'] * $f['months'], $total);
        $share = fn (int $amount) => $base > 0 ? (int) round($amount * 100 / $base) : 0;
        $needs = $share($split['needs']);
        $wants = $share($split['wants']);
        $score = 100;

        if ($wants > 30 && $split['wants'] > 0) {
            $score -= min(50, ($wants - 30) * 3);
            // Le plus gros poste, sauf ceux que la personne assume ou réduit déjà.
            $chosen = array_map('intval', $this->memory->get('wants_ok'));
            $top = $rows->filter(fn ($r) => $r['id'] !== null && self::kindOf($r['name']) === 'wants' && ! in_array((int) $r['id'], $chosen, true))->first();
            $cut = $top ? (int) round($top['amount'] / $f['months'] * 0.2) : 0;
            $this->add($advice, 'wants', 'warning', 'Les envies prennent '.$wants.' % du budget',
                'Restaurants, loisirs, shopping, abonnements : '.$this->m(intdiv($split['wants'], $f['months'])).' par mois. Un conseiller recommande de rester sous 30 %.'
                    .($top ? ' Le plus gros poste : '.e(Str::lower($top['name'])).' ('.$this->m(intdiv($top['amount'], $f['months'])).' par mois) ; en le réduisant de 20 %, vous gagnez '.$this->m($cut * 12).' par an.' : ''),
                'La règle 50 / 30 / 20 : 50 % pour l\'essentiel, 30 % pour les envies, 20 % pour l\'épargne. Ce n\'est pas se priver, c\'est choisir.',
                $top ? 'Fixez un budget de '.$this->m(self::roundUp($top['amount'] / $f['months'] * 0.8)).' par mois pour '.e(Str::lower($top['name'])).'.' : null,
                $cut * 12, route('categories.index'), 'Budgets');
        }
        if ($needs > 60) {
            $score -= min(30, ($needs - 60) * 2);
            $this->add($advice, 'needs', 'info', 'L\'essentiel prend '.$needs.' % du budget',
                'Logement, courses, énergie, assurances, voiture… : '.$this->m(intdiv($split['needs'], $f['months'])).' par mois, au-dessus des 50 % conseillés.',
                'Quand les dépenses obligatoires sont lourdes, chaque euro gagné sur un contrat (assurance, énergie, téléphone) compte toute l\'année.',
                'Faites jouer la concurrence sur une assurance ou un contrat d\'énergie cette année.', null, route('transactions.index', ['type' => 'expense', 'periode' => 'tout']), 'Mouvements');
        }
        if ($total > 0 && $split['other'] * 100 / $total > 25) {
            $this->add($advice, 'uncategorized', 'info', (int) round($split['other'] * 100 / $total).' % des dépenses sans catégorie',
                $this->m(intdiv($split['other'], $f['months'])).' par mois de dépenses perso n\'ont pas de catégorie : le conseiller ne peut pas dire si c\'est de l\'essentiel ou des envies.',
                'Plus les catégories sont justes, plus les conseils sont précis (et l\'app les retient pour les prochains relevés).',
                'Donnez une catégorie aux plus grosses dépenses dans Mouvements.', null, route('transactions.index', ['periode' => 'tout']), 'Mouvements');
        }

        // Budgets dépassés au moins 2 des 3 derniers mois.
        $over = [];
        for ($i = 1; $i <= 3; $i++) {
            foreach ($this->stats->budgets(today()->startOfMonth()->subMonthsNoOverflow($i)) as $row) {
                if ($row['percent'] > 100) {
                    $over[$row['category']->id] = ['category' => $row['category'], 'count' => ($over[$row['category']->id]['count'] ?? 0) + 1, 'spent' => ($over[$row['category']->id]['spent'] ?? 0) + $row['spent']];
                }
            }
        }
        foreach (array_filter($over, fn ($o) => $o['count'] >= 2) as $o) {
            $score -= 10;
            $this->add($advice, 'budget_'.$o['category']->id, 'warning', 'Budget « '.e($o['category']->name).' » dépassé '.$o['count'].' mois sur 3',
                'Budget de '.$this->m($o['category']->monthly_budget).' par mois, dépenses moyennes de '.$this->m(intdiv($o['spent'], $o['count'])).' les mois de dépassement.',
                'Un budget toujours dépassé n\'est plus un repère : soit on le tient, soit on l\'ajuste à la réalité et on économise ailleurs.',
                'Décidez : réduire ce poste, ou remonter le budget et baisser un autre.', null, route('categories.index'), 'Budgets');
        }
        if (! $advice->contains('key', 'wants') && ! MoneyCategory::query()->whereNotNull('monthly_budget')->where('monthly_budget', '>', 0)->exists() && $split['wants'] > 0) {
            $this->add($advice, 'no_budget', 'info', 'Aucun budget fixé',
                'Fixer un plafond aux 2 ou 3 postes qui varient le plus (restaurants, loisirs, shopping) suffit pour garder le contrôle.',
                'L\'app vous prévient à 80 % et à 100 % du budget : vous n\'avez plus à surveiller vous-même.',
                'Fixez un budget pour vos postes « envies ».', null, route('categories.index'), 'Budgets');
        }

        // Postes en hausse ce mois-ci.
        foreach ($this->trends->notable('perso', limit: 2)->where('up', true) as $trend) {
            $this->add($advice, 'trend_'.$trend['id'], 'info', e($trend['sentence']),
                'Ce mois-ci : '.$this->m($trend['current']).', contre '.$this->m($trend['usual']).' d\'habitude à la même date.',
                'Repérer une dérive en cours de mois permet de corriger avant la fin du mois.', null, null, route('trends'), 'Tendances');
        }

        return ['key' => 'spending', 'label' => 'Maîtrise des dépenses', 'weight' => 15, 'score' => max(0, $score), 'summary' => 'Essentiel '.$needs.' % · envies '.$wants.' %'];
    }

    /** Côté pro : trésorerie, revenus irréguliers (se verser un fixe), impayés, notes de frais. */
    private function pro(array $f, Collection $advice): ?array
    {
        $scores = [];
        // Matelas de trésorerie pro.
        if ($f['pro_expense'] > 0 && $f['pro_cash'] !== null) {
            $months = $f['pro_cash'] / $f['pro_expense'];
            $scores[] = (int) round(min(100, $months / $this->profile->cushionMonths() * 100));
            if ($months < 1) {
                $this->add($advice, 'pro_cash', 'warning', 'Trésorerie pro : '.$this->months($months).' de dépenses',
                    'Vos comptes pro ont '.$this->m($f['pro_cash']).' pour '.$this->m($f['pro_expense']).' de dépenses pro par mois. '.($this->profile->cushionMonths() > self::PRO_CUSHION_MONTHS ? 'Comme vos clients paient tard, gardez-en ' : 'Un artisan devrait garder ').$this->profile->cushionMonths().' mois'.($this->profile->cushionMonths() > self::PRO_CUSHION_MONTHS ? '' : ' de dépenses').' d\'avance.',
                    'Les matériaux se paient avant que le client ne règle : sans avance, chaque gros chantier met la trésorerie sous tension.',
                    $this->profile->get('deposit') === 'always' ? 'Demandez un 2e versement au début des travaux, et 30 jours pour payer vos fournisseurs.' : 'Demandez un acompte (30 % à la commande) sur les prochains devis.', null, null, null);
            } elseif ($months >= $this->profile->cushionMonths()) {
                $this->add($advice, 'pro_cash', 'success', 'Trésorerie pro confortable',
                    $this->m($f['pro_cash']).' sur les comptes pro, soit '.$this->months($months).' de dépenses pro.', 'Vous pouvez avancer les matériaux d\'un gros chantier sans stress.', null, null, null, null);
            }
        }

        // Rentrées pro irrégulières : se verser un montant fixe chaque mois.
        $monthly = $this->proMonths();
        $active = array_values(array_filter($monthly, fn ($m) => $m['income'] > 0 || $m['expense'] > 0));
        if (count($active) >= 3 && $f['spend'] > 0) {
            // Ce que l'activité dégage (encaissé − dépensé) face à ce dont vous avez besoin pour vivre.
            $net = (int) round(array_sum(array_column($active, 'net')) / count($active));
            $scores[] = $net >= $f['spend'] ? 100 : ($net > 0 ? 40 : 0);
            if ($net < $f['spend']) {
                $this->add($advice, 'pro_margin', $net <= 0 ? 'danger' : 'warning', 'L\'activité ne couvre pas vos dépenses perso',
                    'Sur '.count($active).' mois, votre activité dégage en moyenne '.$this->m($net).' par mois (encaissé − dépensé côté pro), pour '.$this->m($f['spend']).' de dépenses perso par mois.',
                    'Si la différence est prise sur la trésorerie ou l\'épargne, elle s\'épuise : il faut soit plus de chantiers ou des prix plus hauts, soit moins de dépenses perso.',
                    $this->profile->get('prices') === 'year' ? 'Vos prix sont à jour : cherchez plutôt du côté des chantiers qui rapportent peu et des dépenses perso.' : 'Revoyez vos prix (marge sur les matériaux, taux horaire) sur les prochains devis.', ($f['spend'] - $net) * 12, route('tags.index'), 'Chantiers et projets');
            }
        }
        // Rentrées qui montent et descendent (vu dans les chiffres, ou dit dans le questionnaire).
        $incomes = array_column($active, 'income');
        $mean = $incomes ? array_sum($incomes) / count($incomes) : 0;
        $sd = $incomes ? sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $incomes)) / count($incomes)) : 0;
        $irregular = (count($active) >= 4 && $mean > 0 && $sd / $mean > 0.35) || in_array($this->profile->get('income'), ['irregular', 'seasonal'], true);
        $pay = $this->profile->get('pay');
        if ($pay === 'fixed') {
            $this->add($advice, 'smoothing', 'success', 'Vous vous versez un revenu fixe',
                'C\'est la bonne pratique quand les rentrées varient : vos dépenses perso ne dépendent pas du calendrier des chantiers.',
                'Les bons mois remplissent le compte pro, qui paie les mois creux.', null, null, null, null);
        } elseif ($irregular && $f['spend'] > 0) {
            $salary = self::roundUp($f['spend'] * 1.1, 10000);
            $this->add($advice, 'smoothing', $pay === 'when' || $pay === 'same' ? 'warning' : 'info', 'Rentrées qui varient : versez-vous un fixe',
                (count($active) >= 4 ? 'Vos encaissements varient de '.$this->m((int) min($incomes)).' à '.$this->m((int) max($incomes)).' par mois. ' : 'Vos rentrées montent et descendent selon les chantiers. ')
                    .($f['pro_cash'] === null ? 'Une fois l\'argent de l\'activité sur son propre compte, versez-vous' : 'Versez-vous').' chaque mois le même montant du compte pro vers le compte perso, par exemple '.$this->m($salary).' (vos dépenses perso + 10 % d\'épargne), et laissez le reste sur le compte pro.'
                    .($pay === 'when' ? ' Aujourd\'hui, vous vous versez de l\'argent « quand il y en a » : c\'est ce qui rend les fins de mois imprévisibles.' : ''),
                'Les bons mois paient les mois creux : avec un « salaire » fixe, le budget perso ne dépend plus du calendrier des chantiers.',
                'Programmez un virement fixe pro → perso le même jour chaque mois.', null, route('recurrings.index'), 'Fixes');
        }
        if ($pay === 'same' && ! $advice->contains('key', 'dedicated_account')) {
            $this->add($advice, 'separate', 'info', 'Séparez votre argent perso et pro',
                'Vous m\'avez dit que perso et pro passent par le même compte. Un compte dédié à l\'activité (même un second compte perso) rend tout plus clair : ce que rapportent les chantiers, ce que vous vous versez, ce qui reste.',
                'Mélangés, les deux budgets se cachent l\'un l\'autre : on croit avoir de l\'argent alors qu\'il est déjà dû aux fournisseurs.',
                'Ouvrez un compte pour l\'activité et ajoutez-le dans Comptes.', null, route('accounts.index'), 'Comptes');
        }

        // Ce que les clients doivent (app de devis).
        $summary = $this->settings->get('devis.summary');
        if (is_array($summary)) {
            $overdue = (int) ($summary['overdue_invoices'] ?? 0);
            $toCollect = (int) ($summary['to_collect'] ?? 0);
            $pending = (int) ($summary['pending_quotes'] ?? 0);
            $devisUrl = rtrim((string) $this->settings->get('devis.url', ''), '/') ?: null;
            if ($overdue > 0) {
                $scores[] = max(0, 100 - $overdue * 25);
                $this->add($advice, 'overdue', 'danger', $overdue.' facture'.($overdue > 1 ? 's' : '').' en retard de paiement',
                    $this->m($toCollect).' restent à encaisser auprès de vos clients ; '.$overdue.' facture'.($overdue > 1 ? 's ont' : ' a').' dépassé '.($overdue > 1 ? 'leur' : 'son').' échéance.',
                    'Une facture relancée tôt se paie ; au-delà de 2 mois, les chances baissent nettement. C\'est votre argent, pas une faveur.',
                    'Relancez aujourd\'hui (appel, puis email avec la facture).', $toCollect, $devisUrl, $devisUrl ? 'App de devis' : null);
            } elseif ($toCollect > 0) {
                $scores[] = 100;
            }
            // Carnet court : ces devis sont déjà dans ce conseil-là.
            if ($pending >= 3 && $this->profile->get('workload') !== 'weeks') {
                $this->add($advice, 'quotes', 'info', $pending.' devis en attente de réponse',
                    $this->m((int) ($summary['pending_amount'] ?? 0)).' de devis envoyés attendent la décision du client.',
                    'Un appel une semaine après l\'envoi fait signer bien plus de devis qu\'une attente passive.',
                    'Rappelez les clients des devis de plus de 8 jours.', null, $devisUrl, $devisUrl ? 'App de devis' : null);
            }
        }

        // Notes de frais : votre argent perso avancé pour le pro.
        $claims = (int) -MoneyTransaction::query()->where('claim', 'a_rembourser')->sum('amount');
        if ($claims > 0) {
            $this->add($advice, 'claims', 'warning', $this->m($claims).' de frais pro à vous rembourser',
                'Des dépenses pro payées avec votre argent perso attendent leur remboursement par le compte pro.',
                'Tant que ce n\'est pas remboursé, votre budget perso finance votre activité.', 'Faites le virement pro → perso.', null, route('claims.index'), 'Notes de frais');
        }

        return $scores === [] ? null : ['key' => 'pro', 'label' => 'Activité pro', 'weight' => 10, 'score' => (int) round(array_sum($scores) / count($scores)),
            'summary' => $f['pro_expense'] > 0 && $f['pro_cash'] !== null ? $this->months($f['pro_cash'] / $f['pro_expense']).' de trésorerie' : 'Encaissements suivis'];
    }

    // ---- Conseils hors note ----

    private function subscriptionsAdvice(Collection $advice): void
    {
        $recurring = MoneyRecurring::query()->where('active', true)->whereNull('to_account_id')->where('amount', '<', 0)->with('category')->get()
            ->filter(fn (MoneyRecurring $r) => $r->category && preg_match('/abonnement|telephone|internet|streaming/', self::plain($r->category->name)));
        $yearly = (int) -$recurring->sum(fn (MoneyRecurring $r) => $r->monthlyAmount()) * 12;
        $found = max(0, $this->subscriptions->count() - $advice->filter(fn ($a) => preg_match('/^cancel_(?!f)/', $a['key']))->count());
        if ($yearly >= 30000 || $found > 0) {
            $top = $recurring->sortBy(fn (MoneyRecurring $r) => $r->monthlyAmount())->first();
            $this->add($advice, 'subscriptions', 'info', $yearly > 0 ? 'Abonnements : '.$this->m($yearly).' par an' : $found.' abonnement'.($found > 1 ? 's' : '').' repéré'.($found > 1 ? 's' : '').' dans vos relevés',
                ($yearly > 0 ? 'Abonnements et forfaits dans vos Fixes : '.$recurring->count().($top ? ', le plus cher : « '.e($top->label).' » ('.$this->m(-$top->monthlyAmount() * 12).' par an)' : '').'. ' : '')
                    .($found > 0 ? $found.' autre'.($found > 1 ? 's' : '').' prélèvement'.($found > 1 ? 's' : '').' régulier'.($found > 1 ? 's' : '').' repéré'.($found > 1 ? 's' : '').' dans les relevés, à vérifier.' : ''),
                'Un abonnement oublié se paie toute l\'année. Les conseillers recommandent de les passer en revue une fois par an.',
                'Résiliez ceux que vous n\'avez pas utilisés le mois dernier.', null, route('recurrings.index'), 'Fixes');
        }
    }

    /** Dépenses annuelles ou trimestrielles : à mettre de côté chaque mois pour ne pas être surpris. */
    private function yearlyBills(Collection $advice): void
    {
        $bills = MoneyRecurring::query()->where('active', true)->whereNull('to_account_id')->where('amount', '<', 0)->whereIn('frequency', ['annuel', 'trimestriel'])->get();
        $yearly = (int) -$bills->sum(fn (MoneyRecurring $r) => $r->monthlyAmount() * 12);
        if ($yearly >= 50000) {
            $this->add($advice, 'yearly_bills', 'info', 'Grosses échéances : '.$this->m(self::roundUp($yearly / 12, 1000)).' à prévoir chaque mois',
                $bills->count().' dépense'.($bills->count() > 1 ? 's' : '').' annuelle'.($bills->count() > 1 ? 's' : '').' ou trimestrielle'.($bills->count() > 1 ? 's' : '').' : '.$this->m($yearly).' par an ('
                    .e($bills->sortBy('amount')->take(3)->pluck('label')->implode(', ')).').',
                'Lissées sur 12 mois, ces échéances ne déséquilibrent plus le mois où elles tombent.',
                'Mettez cette somme chaque mois sur un livret « échéances ».', null, route('recurrings.index'), 'Fixes');
        }
    }

    /** Argent qui dort sur le compte courant. */
    private function idleMoney(array $f, Collection $advice): void
    {
        if ($f['spend'] <= 0) {
            return;
        }
        // Sans compte réservé à l'activité, une partie du solde sert à payer les prochains chantiers.
        $excess = $f['current'] - (int) round($f['spend'] * 1.5) - ($f['pro_cash'] === null ? $f['pro_expense'] * $this->profile->cushionMonths() : 0);
        if ($excess < 100000) {
            return;
        }
        $safetyGap = max(0, $f['spend'] * $this->profile->safetyMonths() - $f['liquid']);
        if ($safetyGap > 0) {
            $move = self::roundUp(min($excess, $safetyGap), 10000);
            $this->add($advice, 'idle', 'info', $this->m($move).' à placer sur un livret',
                'Votre compte courant perso a '.$this->m($f['current']).', bien plus que le mois et demi de dépenses utile au quotidien. Placé sur un livret, cet argent compte pour votre épargne de précaution et rapporte des intérêts.',
                'Sur un compte courant, l\'argent ne rapporte rien et perd de la valeur avec l\'inflation.', 'Virez '.$this->m($move).' vers votre livret.', null, route('accounts.index'), 'Comptes');
        } else {
            $this->add($advice, 'idle', 'info', $this->m(self::roundUp($excess, 10000)).' dorment sur le compte courant',
                'Votre épargne de précaution est faite et le compte courant garde '.$this->m($excess).' de plus que le nécessaire.',
                'Pour un projet à plus de 5 ans, '.$this->placement().' a toutes les chances de faire mieux qu\'un livret. Prenez conseil auprès d\'un professionnel agréé avant d\'investir.',
                'Décidez d\'un objectif pour cet argent (projet, retraite, immobilier).', null, route('goals.index'), 'Objectifs');
        }
    }

    /** Placements : trop de crypto, pas d'épargne retraite. */
    private function investments(array $f, Collection $advice): void
    {
        $investments = $f['investments'];
        $total = (int) $investments->sum('current_balance') + $f['liquid'];
        $crypto = (int) $investments->where('kind', 'crypto')->sum('current_balance');
        if ($total > 0 && $crypto > 0 && $crypto * 100 / $total > 10) {
            $this->add($advice, 'crypto', 'warning', 'Crypto : '.(int) round($crypto * 100 / $total).' % de votre épargne',
                $this->m($crypto).' en crypto-monnaies sur '.$this->m($total).' d\'épargne et de placements.',
                'Ces placements peuvent perdre plus de la moitié de leur valeur en quelques mois : un conseiller recommande de ne pas y mettre plus de 5 à 10 % de son épargne.',
                'Ne renforcez pas ; si possible, rééquilibrez vers des placements moins risqués.', null, route('accounts.index'), 'Comptes');
        }
        if ($this->profile->get('retirement') === null && $f['spend'] > 0 && $f['liquid'] >= $f['spend'] * $this->profile->safetyMonths() && $investments->where('kind', 'retraite')->isEmpty() && $investments->where('kind', 'assurance_vie')->isEmpty()) {
            $this->add($advice, 'retirement', 'info', 'Pensez à votre retraite',
                'Votre épargne de précaution est faite, mais aucun compte d\'épargne retraite ou d\'assurance-vie n\'est suivi dans l\'app.',
                'La retraite d\'un artisan est souvent modeste : commencer tôt, même avec de petits versements réguliers, change beaucoup sur 20 ans.',
                'Renseignez-vous sur un PER ou une assurance-vie auprès d\'un conseiller agréé.', null, route('accounts.index'), 'Comptes');
        }
    }

    /** Pourquoi cet objectif d'épargne de précaution (d'après le questionnaire). */
    private function safetyReason(): string
    {
        if ($this->profile->partnerCovers()) {
            return $this->profile->safetyMonths().' mois : l\'autre revenu du foyer couvre l\'essentiel';
        }
        $reason = $this->profile->safetyMonths().' mois pour '.($this->profile->independent() ? 'un indépendant aux rentrées qui varient' : 'un salarié aux rentrées régulières');
        if ((int) $this->profile->get('children', 0) > 0 && $this->profile->get('household') !== 'couple2') {
            $reason .= ', dont un de plus pour les enfants';
        }

        return $reason;
    }

    /** Placement à long terme qui correspond au rapport au risque déclaré. */
    private function placement(): string
    {
        return match ($this->profile->get('risk')) {
            'prudent' => 'un placement sans risque de perte (fonds en euros d\'une assurance-vie)',
            'balanced' => 'une assurance-vie qui mélange fonds en euros et unités de compte',
            'dynamic' => 'un placement en actions sur le long terme (PEA, unités de compte), en acceptant des baisses passagères',
            default => 'un placement à long terme (assurance-vie, PEA, PER)',
        };
    }

    /**
     * Mois creux d'après les encaissements pro des 12 derniers mois : ceux sous la moitié
     * de la moyenne (seulement avec assez d'historique).
     *
     * @return list<int>
     */
    public function suggestedLowMonths(): array
    {
        $months = $this->proMonths();
        $active = array_filter($months, fn ($m) => $m['income'] > 0 || $m['expense'] > 0);
        if (count($active) < 8) {
            return [];
        }
        $mean = array_sum(array_column($active, 'income')) / count($active);
        $low = [];
        foreach ($months as $m) {
            if ($m['income'] < $mean * 0.5) {
                $low[] = $m['month'];
            }
        }
        sort($low);

        return count($low) >= 1 && count($low) <= 4 ? $low : [];
    }

    /** Mois creux à venir : les préparer avant qu'ils arrivent. */
    private function seasonal(array $f, Collection $advice): void
    {
        $months = $this->profile->lowMonths();
        $guessed = false;
        if ($months === [] && ! $this->saysNoLowMonths() && in_array($this->profile->get('income'), [null, 'seasonal', 'irregular'], true)) {
            [$months, $guessed] = [$this->suggestedLowMonths(), true];
        }
        if ($months === [] || $f['spend'] <= 0) {
            return;
        }
        // La prochaine période creuse dans les 5 mois, et combien de mois elle dure.
        $month = fn (int $ahead) => ((int) today()->month + $ahead - 1) % 12 + 1;
        for ($ahead = 0; $ahead <= 5 && ! in_array($month($ahead), $months, true); $ahead++);
        if ($ahead > 5) {
            return;
        }
        $period = [];
        for ($i = $ahead; count($period) < 12 && in_array($month($i), $months, true); $i++) {
            $period[] = $month($i);
        }
        $names = AdvisorProfile::monthList($period);
        $reserve = $f['spend'] * count($period);
        $lead = ($guessed ? 'D\'après vos encaissements, vos mois les plus creux sont '.$names.' : ils commencent' : 'Vos mois creux ('.$names.') commencent').' dans '.$ahead.' mois';
        $why = 'Un artisan gagne souvent plus en quelques mois que le reste de l\'année : ce qui est mis de côté avant les mois creux évite le découvert pendant.';
        if ($ahead === 0) {
            $this->add($advice, 'low_months', $f['liquid'] >= $reserve ? 'info' : 'warning', 'Vous êtes dans vos mois creux',
                ($guessed ? 'D\'après vos encaissements, '.$names.' sont vos mois les plus creux.' : 'C\'est la période creuse ('.$names.').').' Puisez dans l\'épargne de précaution plutôt que dans le découvert, et reconstituez-la dès que les chantiers reprennent.',
                $why, 'Gardez les dépenses non urgentes pour la reprise.', null, route('calendar'), 'Calendrier');
        } elseif ($f['liquid'] >= $reserve) {
            $this->add($advice, 'low_months', 'success', 'Vos mois creux sont couverts',
                $lead.' : votre épargne ('.$this->m($f['liquid']).') couvre déjà '.count($period).' mois de dépenses perso.', $why, null, null, null, null);
        } else {
            $monthly = self::roundUp(($reserve - $f['liquid']) / $ahead);
            $this->add($advice, 'low_months', 'warning', 'Mois creux dans '.$ahead.' mois : prévoyez '.$this->m($reserve),
                $lead.'. Pour les passer sans stress, gardez '.$this->m($reserve).' de côté ('.count($period).' mois de dépenses perso) : il manque '.$this->m($reserve - $f['liquid']).'.',
                $why, 'Mettez '.$this->m($monthly).' de côté chaque mois d\'ici là, pris sur les bons mois de chantier.', null, route('goals.index'), 'Objectifs');
        }
    }

    /** Auto-entrepreneur : seuils de TVA et du régime, compte bancaire dédié (seuils 2026). */
    private function microEntrepreneur(array $f, Collection $advice): void
    {
        if (! $this->profile->micro()) {
            return;
        }
        $mixed = $this->profile->get('activity') === 'mixed';
        [$vat, $vatMax, $ceiling] = $mixed ? [self::VAT_MIXED, self::VAT_MIXED_MAX, self::MICRO_MIXED] : [self::VAT_SERVICES, self::VAT_SERVICES_MAX, self::MICRO_SERVICES];
        $year = today()->year;
        $ytd = $this->totals('pro', today()->startOfYear(), today(), false)['income'];
        $last = $this->totals('pro', today()->subYearNoOverflow()->startOfYear(), today()->subYearNoOverflow()->endOfYear(), false)['income'];
        // Projection sur l'année (pas avant février : trop tôt pour dire).
        $projected = today()->month >= 2 ? (int) round($ytd / (today()->dayOfYear / (today()->isLeapYear() ? 366 : 365))) : $ytd;
        $labour = $mixed ? ' La main-d\'œuvre seule doit aussi rester sous '.$this->m(self::VAT_SERVICES).'.' : '';
        $why = 'Seuils 2026 de la micro-entreprise (service-public.fr), calculés sur ce qui est encaissé dans l\'année civile. L\'app compte les encaissements pro notés : vérifiez avec vos déclarations.';
        $url = route('transactions.index', ['type' => 'income', 'periode' => 'annee']);

        if ($this->profile->get('vat') !== 'vat') {
            if ($last > $vat) {
                $this->add($advice, 'vat', 'warning', 'TVA : la franchise ne s\'applique plus en '.$year,
                    'D\'après l\'app, vous avez encaissé '.$this->m($last).' côté pro en '.($year - 1).', au-dessus du seuil de '.$this->m($vat).' : la TVA est due cette année.'.$labour,
                    $why, 'Vérifiez avec votre centre des impôts ou un comptable, et ajoutez la TVA à vos devis.', null, $url, 'Encaissements');
            } elseif ($ytd > $vatMax) {
                $this->add($advice, 'vat', 'danger', 'Seuil de TVA dépassé : TVA due dès maintenant',
                    'Vos encaissements pro de '.$year.' atteignent '.$this->m($ytd).', au-dessus de '.$this->m($vatMax).' : la TVA s\'applique dès le dépassement.'.$labour,
                    $why, 'Contactez votre centre des impôts (ou un comptable) et passez vos devis en TTC.', null, $url, 'Encaissements');
            } elseif ($ytd > $vat) {
                $this->add($advice, 'vat', 'warning', 'TVA à facturer à partir du 1er janvier',
                    'Vos encaissements pro de '.$year.' ('.$this->m($ytd).') dépassent '.$this->m($vat).' : vous gardez la franchise jusqu\'au 31 décembre, mais la TVA sera due l\'an prochain (et tout de suite au-delà de '.$this->m($vatMax).').'.$labour,
                    $why, 'Préparez des prix TTC pour vos devis de l\'an prochain.', null, $url, 'Encaissements');
            } elseif ($projected > $vat || $ytd > $vat * 0.8) {
                $this->add($advice, 'vat', 'info', 'Vous approchez du seuil de TVA',
                    $this->m($ytd).' encaissés depuis janvier'.($projected > $ytd ? ' ; à ce rythme, environ '.$this->m($projected).' sur l\'année' : '').'. Au-delà de '.$this->m($vat).', la TVA s\'applique (dès le dépassement au-delà de '.$this->m($vatMax).').'.$labour,
                    $why, 'Anticipez : vos prix devront peut-être inclure la TVA.', null, $url, 'Encaissements');
            }
        }

        if ($ytd > $ceiling) {
            $this->add($advice, 'micro_ceiling', 'warning', 'Plafond de la micro-entreprise dépassé',
                'Vos encaissements pro de '.$year.' ('.$this->m($ytd).') dépassent le plafond de '.$this->m($ceiling).'. Deux années de suite au-dessus, et vous sortez du régime au 1er janvier suivant.',
                $why, 'Parlez-en à un comptable : passer au réel ou en société peut être plus intéressant.', null, $url, 'Encaissements');
        } elseif ($ytd > $ceiling * 0.8 || ($projected > $ceiling && today()->month >= 4)) {
            $this->add($advice, 'micro_ceiling', 'info', 'Vous approchez du plafond de la micro-entreprise',
                $this->m($ytd).' encaissés depuis janvier pour un plafond de '.$this->m($ceiling).'.',
                $why, 'Faites le point avec un comptable avant la fin de l\'année.', null, $url, 'Encaissements');
        }

        // Compte bancaire dédié : obligatoire après 2 années civiles à plus de 10 000 €.
        $hasPro = $f['pro_cash'] !== null;
        if ($last > self::DEDICATED_ACCOUNT && $ytd > self::DEDICATED_ACCOUNT && ($this->profile->get('pay') === 'same' || ! $hasPro)) {
            $this->add($advice, 'dedicated_account', 'warning', 'Compte bancaire dédié obligatoire',
                'Plus de '.$this->m(self::DEDICATED_ACCOUNT).' encaissés en '.($year - 1).' et en '.$year.' : en micro-entreprise, un compte réservé à l\'activité devient obligatoire (un second compte perso suffit).',
                'C\'est la loi (au-delà de 10 000 € de chiffre d\'affaires deux années civiles de suite), et c\'est surtout plus clair pour suivre ce que rapporte l\'activité.',
                'Ouvrez un compte pour l\'activité et ajoutez-le dans Comptes.', null, route('accounts.index'), 'Comptes');
        }
    }

    /** Prévoyance et retraite : ce qu'un conseiller vérifie toujours chez un indépendant. */
    private function protection(array $f, Collection $advice): void
    {
        if (! $this->profile->independent()) {
            return;
        }
        $answer = $this->profile->get('protection');
        if (in_array($answer, ['no', 'unknown'], true)) {
            $family = (int) $this->profile->get('children', 0) > 0 || $this->profile->get('household') === 'couple1';
            $this->add($advice, 'protection', 'warning', 'Protégez vos revenus en cas d\'arrêt',
                'Dans le bâtiment, un accident arrive vite. En indépendant, les indemnités en cas d\'arrêt sont faibles'
                    .($f['spend'] > 0 ? ' : 3 mois sans travailler, c\'est '.$this->m($f['spend'] * 3).' de dépenses perso à couvrir quand même.' : '.')
                    .($family ? ' Votre foyer compte sur vos rentrées.' : ''),
                'Une prévoyance (arrêt de travail, invalidité) verse un revenu quand vous ne pouvez plus travailler ; elle coûte bien moins qu\'un mois sans chantier.',
                'Demandez des devis de prévoyance à 2 ou 3 assureurs (ou à votre banque).', null, null, null);
        } elseif ($answer === 'yes' && $this->profile->get('protection_wait') === 'unknown') {
            $this->add($advice, 'protection', 'info', 'Prévoyance : vérifiez à partir de quand elle paie',
                'Vous êtes couvert, mais vous ne savez pas après combien de jours d\'arrêt l\'argent arrive.', 'Certains contrats ne paient qu\'après 30 ou 90 jours : jusque-là, c\'est votre épargne qui fait vivre le foyer.',
                'Cherchez « franchise » sur votre contrat, ou demandez à l\'assureur.', null, null, null);
        } elseif ($answer === 'yes' && $this->profile->get('protection_wait') === 'long' && $f['liquid'] < $f['spend'] * 3) {
            $this->add($advice, 'protection', 'warning', 'Votre prévoyance paie tard : gardez 3 mois de réserve',
                'Elle ne verse rien avant 2 mois d\'arrêt au moins. Le temps que l\'argent arrive, prévoyez 3 mois de dépenses perso, soit '.$this->m($f['spend'] * 3).'. Vous avez '.$this->m($f['liquid']).' d\'épargne disponible.',
                'Un arrêt long commence toujours par des semaines sans revenu.', 'Construisez cette réserve, ou demandez le prix d\'une franchise plus courte.', null, null, null);
        } elseif ($answer === 'yes') {
            $this->add($advice, 'protection', 'success', 'Vos revenus sont protégés en cas d\'arrêt',
                'Vous avez une prévoyance : un accident ne mettrait pas votre budget à terre.', 'Pensez à vérifier une fois par an que le montant couvert suit vos dépenses.', null, null, null, null);
        }
        if ($this->profile->get('retirement') === 'none') {
            $safetyDone = $f['spend'] > 0 && $f['liquid'] >= $f['spend'] * $this->profile->safetyMonths();
            $years = $this->yearsAhead();
            $this->add($advice, 'retirement', $years === 10 ? 'warning' : 'info', 'Votre retraite se prépare maintenant',
                ($this->profile->micro()
                    ? 'En micro-entreprise, vos droits à la retraite dépendent du chiffre d\'affaires déclaré : les années modestes en valident peu, et la pension sera faible.'
                    : 'La retraite d\'un indépendant est souvent modeste.')
                    .' Vous m\'avez dit n\'avoir rien prévu'.($safetyDone ? '.' : ' : commencez une fois l\'épargne de précaution faite.')
                    .($years !== null ? ' Il vous reste environ '.$years.' ans : 100 € par mois, c\'est déjà '.number_format($years * 1200, 0, ',', "\u{202F}").' € versés, sans compter ce qu\'ils rapportent.' : ''),
                'Commencer tôt, même avec de petits versements réguliers, change beaucoup sur 20 ans.',
                'Renseignez-vous sur '.$this->placement().' ou un PER auprès d\'un conseiller agréé.', null, null, null);
        }
    }

    /** Les projets dits dans le questionnaire. */
    private function projects(array $f, Collection $advice): void
    {
        $projects = (array) $this->profile->get('projects', []);
        if ($projects === []) {
            return;
        }
        if (in_array('home', $projects, true) && $this->profile->get('housing') !== 'owner' && $f['inflow'] > 0) {
            $capacity = (int) round($f['inflow'] * self::DEBT_MAX / 100) - $f['credit_monthly'];
            $this->add($advice, 'project_home', 'info', 'Projet logement : ce que regardera la banque',
                ($capacity > 0
                    ? 'Avec vos rentrées actuelles, les banques accepteraient une mensualité d\'environ '.$this->m($capacity).' (35 % de ce qui arrive, moins vos crédits).'
                    : 'Vos crédits actuels prennent déjà toute la marge (35 % de ce qui arrive) : il faudra en finir un avant.')
                    .($this->profile->independent() ? ' En indépendant, elles demandent en général 2 à 3 ans d\'activité et regardent vos déclarations de chiffre d\'affaires.' : '')
                    .' Prévoyez un apport, au moins pour les frais de notaire (7 à 8 % du prix dans l\'ancien).',
                'Des comptes réguliers (un fixe versé chaque mois, pas de découvert, une épargne qui monte) rassurent la banque autant que le montant gagné.',
                'Créez un objectif « Apport » et visez des relevés sans découvert.', null, route('goals.index'), 'Objectifs');
        }
        if (in_array('debts', $projects, true) && $f['credits']->isNotEmpty() && ! $advice->contains('key', 'expensive_credit')) {
            $first = $f['credits']->sortByDesc('rate')->first();
            $this->add($advice, 'project_debts', 'info', 'Rembourser vos dettes : commencez par « '.e($first->name).' »',
                'C\'est votre crédit le plus cher ('.number_format($first->rate / 100, 2, ',', ' ').' %). Payez les autres normalement et mettez tout ce que vous pouvez en plus sur celui-ci.',
                'Rembourser d\'abord le taux le plus élevé est la méthode qui coûte le moins d\'intérêts.', 'Demandez à la banque les conditions d\'un remboursement anticipé.', null, route('credits.show', $first), 'Voir le crédit');
        }
        if (in_array('business', $projects, true) && $f['pro_expense'] > 0 && $f['pro_cash'] !== null) {
            $this->add($advice, 'project_business', 'info', 'Développer l\'activité : gardez une avance',
                'Avant d\'acheter du matériel ou d\'embaucher, gardez au moins '.$this->profile->cushionMonths().' mois de dépenses pro en trésorerie ('.$this->m($f['pro_expense'] * $this->profile->cushionMonths()).') ; aujourd\'hui : '.$this->m($f['pro_cash']).'.',
                'Une embauche ou un gros matériel ajoute des charges tous les mois, même les mois creux.',
                'Pour un gros achat, comparez crédit pro et location (leasing) pour garder la trésorerie.', null, null, null);
        }
        // Projets sans objectif dans l'app : leur en donner un.
        $named = $this->unplannedProjects($projects);
        if ($named !== [] && ! MoneyGoal::query()->whereNull('archived_at')->where('kind', 'epargne')->exists()) {
            $this->add($advice, 'project_goals', 'info', 'Vos projets : donnez-leur un objectif',
                'Vous m\'avez parlé de : '.e(implode(', ', $named)).'. Créez un objectif pour chacun, avec un montant et une date : l\'app calcule ce qu\'il faut mettre de côté chaque mois et suit le rythme.',
                'Un projet avec un montant, une date et un versement automatique se réalise ; sans, il reste un souhait.', 'Créez vos objectifs.', null, route('goals.index'), 'Objectifs');
        }
    }

    /** Objectifs d'épargne en retard sur leur échéance. */
    private function goalsAdvice(Collection $advice): void
    {
        foreach (MoneyGoal::query()->whereNull('archived_at')->where('kind', 'epargne')->whereNotNull('deadline')->with('account')->get() as $goal) {
            $progress = $this->stats->goal($goal);
            $needed = $progress['needed_monthly'] ?? null;
            if ($needed === null || ($progress['monthly_auto'] ?? 0) >= $needed) {
                continue;
            }
            $this->add($advice, 'goal_'.$goal->id, 'info', 'Objectif « '.e($goal->name).' » : '.$this->m($needed).' par mois',
                'Pour l\'atteindre le '.$goal->deadline->format('d/m/Y').', il faut mettre '.$this->m($needed).' de côté chaque mois'
                    .(($progress['monthly_auto'] ?? 0) > 0 ? ' ; les versements automatiques n\'en font que '.$this->m($progress['monthly_auto']).'.' : ' ; aucun versement automatique n\'est prévu.'),
                'Un objectif sans versement automatique reste un souhait. Avec, il devient un plan.', 'Programmez un versement automatique vers cet objectif.', null, route('goals.show', $goal), 'Voir l\'objectif');
        }
    }

    /** Ce qui rend les conseils plus justes : relevés à jour, comptes mixtes classés, qui doit quoi. */
    private function housekeeping(array $f, Collection $advice): void
    {
        $last = MoneyTransaction::query()->whereIn('source', ['import', 'banque', 'manual', 'devis'])->whereDate('occurred_on', '<=', today())->max('occurred_on');
        if ($last === null) {
            $this->add($advice, 'start', 'warning', 'Importez vos relevés pour commencer',
                'Le conseiller a besoin d\'au moins un mois de mouvements pour faire votre bilan.', 'Les conseils viennent de vos vrais chiffres : plus il y a d\'historique (3 mois idéalement), plus ils sont justes.',
                'Importez les relevés PDF des 3 derniers mois de chaque compte.', null, route('import.create'), 'Mettre un relevé PDF');

            return;
        }
        if (Carbon::parse($last)->lt(today()->subDays(21)) && ! MoneyBankLink::query()->followed()->exists()) {
            $this->add($advice, 'stale', 'info', 'Derniers mouvements le '.Carbon::parse($last)->format('d/m'),
                'Rien n\'a été importé ou noté depuis : le bilan risque de ne pas refléter la situation actuelle.', 'Un bilan à jour, c\'est un relevé importé chaque mois.',
                'Importez votre dernier relevé.', null, route('import.create'), 'Mettre un relevé PDF');
        }
        $pending = ClassifyController::pending()->count();
        if ($pending > 0) {
            $this->add($advice, 'classify', 'info', $pending.' opération'.($pending > 1 ? 's' : '').' à classer perso ou pro',
                'Sur un compte mixte, le conseiller ne sait pas si ces dépenses sont perso ou pro.', 'Mélanger perso et pro fausse les deux bilans ; à terme, deux comptes séparés simplifient tout.',
                'Classez-les en quelques secondes.', null, route('transactions.classify'), 'À classer');
        }
        $late = MoneyPerson::query()->whereNull('archived_at')->withSum('entries', 'amount')->get()->filter(fn (MoneyPerson $p) => $p->isOverdue());
        if ($late->isNotEmpty()) {
            $this->add($advice, 'loans', 'info', $this->m((int) $late->sum(fn (MoneyPerson $p) => $p->balance())).' prêtés à rembourser',
                e($late->pluck('name')->implode(', ')).' : la date de remboursement prévue est passée.', 'Un rappel simple et amical évite que ça traîne.', 'Faites un petit rappel.', null, route('loans.index'), 'Qui me doit quoi');
        }
    }

    // ---- Outils ----

    private function automaticSaving(): bool
    {
        return MoneyRecurring::query()->where('active', true)->whereNotNull('to_account_id')
            ->whereIn('to_account_id', MoneyAccount::query()->whereIn('kind', [...self::LIQUID_KINDS, ...self::INVESTMENT_KINDS, 'objectif'])->select('id'))
            ->exists();
    }

    /** essentiel, envie ou autre, d'après le nom de la catégorie. */
    public static function kindOf(string $name): string
    {
        $plain = self::plain($name);
        $words = preg_split('/[^a-z]+/', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Début d'un mot (« eau » n'est pas dans « cadeaux »), ou expression entière.
        $has = fn (string $keyword) => str_contains($keyword, ' ')
            ? str_contains($plain, $keyword)
            : collect($words)->contains(fn ($word) => str_starts_with($word, $keyword));
        foreach (['needs' => self::NEEDS, 'wants' => self::WANTS] as $kind => $keywords) {
            foreach ($keywords as $keyword) {
                if ($has($keyword)) {
                    return $kind;
                }
            }
        }

        return 'other';
    }

    private static function plain(string $text): string
    {
        return Str::of($text)->ascii()->lower()->value();
    }

    /** Arrondi au-dessus (par défaut à la dizaine d'euros). */
    private static function roundUp(float|int $cents, int $step = 1000): int
    {
        // Au centime d'abord : 2 000 € × 1,1 donne 2 200,0000003 €, à ne pas monter au palier suivant.
        return (int) (ceil(round($cents) / $step) * $step);
    }

    /** Montant arrondi à l'euro, flouté en mode discret. */
    private function m(int $cents): string
    {
        return '<span class="m-amt">'.e(Money::rounded($cents)).'</span>';
    }

    /** « 8 mois », « 2 ans et 5 mois ». */
    private function duration(int $months): string
    {
        $years = intdiv($months, 12);
        $rest = $months % 12;

        return trim(($years ? $years.' an'.($years > 1 ? 's' : '') : '').($years && $rest ? ' et ' : '').($rest ? $rest.' mois' : ''));
    }

    /** « 4,2 mois », « 1 mois », « moins d'un mois ». */
    private function months(float $months): string
    {
        if ($months < 0.95) {
            return $months < 0.05 ? '0 mois' : number_format($months, 1, ',', ' ').' mois';
        }

        return number_format($months, $months >= 9.95 ? 0 : 1, ',', ' ').' mois';
    }

    /**
     * Un conseil. Le titre et le texte sont du HTML déjà échappé ; pourquoi et action aussi.
     */
    private function add(Collection $advice, string $key, string $level, string $title, string $text, string $why, ?string $action, ?int $gain, ?string $url, ?string $link): void
    {
        // « 20 % », « 18 % » : le signe ne part jamais seul à la ligne.
        [$title, $text, $why] = array_map(fn ($s) => str_replace(' %', "\u{202F}%", $s), [$title, $text, $why]);
        $action = $action === null ? null : str_replace(' %', "\u{202F}%", $action);
        $advice->push(compact('key', 'level', 'title', 'text', 'why', 'action', 'gain', 'url', 'link'));
    }
}
