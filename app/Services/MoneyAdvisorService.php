<?php

namespace App\Services;

use App\Http\Controllers\ClassifyController;
use App\Models\MoneyAccount;
use App\Models\MoneyCategory;
use App\Models\MoneyCredit;
use App\Models\MoneyGoal;
use App\Models\MoneyPerson;
use App\Models\MoneyRecurring;
use App\Models\MoneyTransaction;
use App\Support\Money;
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
    /** Épargne de précaution conseillée à un indépendant, en mois de dépenses perso. */
    public const SAFETY_MONTHS = 6;

    /** En dessous : l'épargne de précaution est trop mince. */
    public const SAFETY_MIN_MONTHS = 3;

    /** Trésorerie pro conseillée, en mois de dépenses pro. */
    public const PRO_CUSHION_MONTHS = 2;

    /** Taux d'épargne : minimum, et bon niveau (en % de ce qui arrive). */
    public const SAVING_MIN = 10;

    public const SAVING_GOOD = 20;

    /** Endettement (mensualités / revenus) : à surveiller, et maximum des banques. */
    public const DEBT_WATCH = 25;

    public const DEBT_MAX = 35;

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

    private const LEVELS = ['danger' => 3, 'warning' => 2, 'info' => 1, 'success' => 0];

    /** @var array<string, mixed>|null */
    private ?array $report = null;

    public function __construct(
        private readonly MoneyStatsService $stats,
        private readonly MoneyForecastService $forecast,
        private readonly MoneyTrendService $trends,
        private readonly MoneySubscriptionService $subscriptions,
        private readonly Settings $settings,
    ) {}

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
            $pillars[] = $this->pro($f, $advice);
            $this->subscriptionsAdvice($advice);
            $this->yearlyBills($advice);
            $this->idleMoney($f, $advice);
            $this->investments($f, $advice);
            $this->goalsAdvice($advice);
        }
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
        if ($score !== null && $safety && $safety['score'] < self::SAFETY_MIN_MONTHS / self::SAFETY_MONTHS * 100) {
            $score = min($score, 59);
        }

        $advice = $advice->sortBy([
            fn ($a, $b) => self::LEVELS[$b['level']] <=> self::LEVELS[$a['level']],
            fn ($a, $b) => ($b['gain'] ?? 0) <=> ($a['gain'] ?? 0),
        ])->values();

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
            'figures' => $f,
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
        $perso = $this->stats->totals('perso', $from, $to);
        $pro = $this->stats->totals('pro', $from, $to);
        $pay = $this->transfersBetween('pro', 'perso', $from, $to) - $this->transfersBetween('perso', 'pro', $from, $to);

        $accounts = $this->stats->accounts();
        $goalAccounts = MoneyGoal::query()->whereNull('archived_at')->whereNotNull('account_id')->pluck('account_id')->all();
        $persoAccounts = $accounts->where('scope', 'perso');
        $liquid = (int) $persoAccounts->filter(fn (MoneyAccount $a) => in_array($a->kind, self::LIQUID_KINDS, true) && ! in_array($a->id, $goalAccounts, true))->sum('current_balance');
        $current = (int) $persoAccounts->filter(fn (MoneyAccount $a) => $a->group() === 'courant')->sum('current_balance');
        $investments = $persoAccounts->filter(fn (MoneyAccount $a) => in_array($a->kind, self::INVESTMENT_KINDS, true));
        $proCash = (int) $accounts->where('scope', 'pro')->filter(fn (MoneyAccount $a) => in_array($a->group(), ['courant', 'epargne'], true))->sum('current_balance');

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
            'pro_cash' => $proCash,
            'investments' => $investments,
            'credits' => $persoCredits,
            'credit_monthly' => (int) $persoCredits->sum(fn (MoneyCredit $c) => $c->monthly + $c->insurance),
        ];
    }

    /** Virements de vos comptes d'un côté vers ceux de l'autre (pro → perso : ce que vous vous versez). */
    private function transfersBetween(string $fromScope, string $toScope, Carbon $from, Carbon $to): int
    {
        return (int) DB::table('money_transactions as t')
            ->join('money_transactions as o', function ($join) {
                $join->on('o.transfer_key', '=', 't.transfer_key')->whereColumn('o.id', '!=', 't.id');
            })
            ->join('money_accounts as a', 'a.id', '=', 't.account_id')
            ->join('money_accounts as b', 'b.id', '=', 'o.account_id')
            ->where('t.kind', 'transfer')->where('t.amount', '>', 0)
            ->where('a.scope', $toScope)->where('b.scope', $fromScope)
            ->whereDate('t.occurred_on', '>=', $from)->whereDate('t.occurred_on', '<=', $to)
            ->sum('t.amount');
    }

    // ---- Piliers ----

    /** Épargne de précaution : de quoi tenir 6 mois sans rentrée (chantier annulé, arrêt maladie…). */
    private function safety(array $f, Collection $advice): ?array
    {
        if ($f['spend'] <= 0) {
            return null;
        }
        $target = $f['spend'] * self::SAFETY_MONTHS;
        $covered = $f['liquid'] / $f['spend'];
        $missing = max(0, $target - $f['liquid']);
        $score = (int) round(min(100, $covered / self::SAFETY_MONTHS * 100));
        $summary = $this->months($covered).' de dépenses de côté';
        $url = route('accounts.index');

        if ($covered >= self::SAFETY_MONTHS) {
            $this->add($advice, 'safety', 'success', 'Épargne de précaution complète',
                'Vos livrets couvrent '.$this->months($covered).' de dépenses perso ('.$this->m($f['liquid']).') : c\'est le matelas conseillé à un indépendant.',
                'Un imprévu (chantier annulé, arrêt maladie, panne du camion) ne vous mettra pas en difficulté.', null, null, $url, 'Comptes');
        } else {
            // Ce qui est réaliste chaque mois : ce qui reste déjà, ou au moins 10 % de ce qui arrive.
            $monthly = self::roundUp(max(5000, $f['saved'] > 0 ? $f['saved'] : $f['inflow'] * self::SAVING_MIN / 100));
            $this->add($advice, 'safety', $covered < self::SAFETY_MIN_MONTHS ? 'danger' : 'warning',
                'Épargne de précaution : '.$this->months($covered).' sur '.self::SAFETY_MONTHS,
                'Vous avez '.$this->m($f['liquid']).' disponibles sur vos livrets, soit '.$this->months($covered).' de vos dépenses perso ('.$this->m($f['spend']).' par mois). '
                    .'L\'objectif pour un artisan : '.$this->m($target).'. Il manque '.$this->m($missing).'.',
                'Vos rentrées dépendent des chantiers : sans réserve, un mois creux ou un client qui paie en retard se finit au découvert. C\'est la première chose à construire, avant tout placement.',
                ($this->automaticSaving() ? 'Portez votre virement automatique vers le livret à ' : 'Programmez un virement automatique de ').$this->m($monthly).' par mois, juste après vos rentrées : objectif atteint en '.$this->duration((int) ceil($missing / $monthly)).'.',
                null, $url, 'Comptes');
        }

        return ['key' => 'safety', 'label' => 'Épargne de précaution', 'weight' => 25, 'score' => $score, 'summary' => $summary];
    }

    /** Taux d'épargne : la part de ce qui arrive qui reste à la fin du mois. */
    private function savingRate(array $f, Collection $advice): ?array
    {
        if ($f['inflow'] <= 0) {
            if ($f['spend'] > 0) {
                $this->add($advice, 'saving', 'warning', 'Aucune rentrée perso enregistrée',
                    'Ces derniers mois, l\'app voit '.$this->m($f['spend']).' de dépenses perso par mois mais aucune rentrée sur vos comptes perso.',
                    'Sans vos rentrées perso (ce que vous vous versez depuis le compte pro, salaire, aides), le conseiller ne peut pas calculer ce que vous mettez de côté.',
                    'Importez les relevés du compte perso, ou notez les virements du compte pro vers le compte perso.', null, route('import.create'), 'Importer un relevé');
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
                'Repérez 2 ou 3 postes à réduire (voir « Où part l\'argent » ci-dessous) et fixez-leur un budget.', -$f['saved'] * 12, route('categories.index'), 'Budgets');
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
        $safetyDone = $f['spend'] > 0 && $f['liquid'] >= $f['spend'] * self::SAFETY_MONTHS;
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
        if ($credits->isEmpty()) {
            $this->add($advice, 'debt', 'success', 'Aucun crédit perso en cours',
                'Pas de mensualité à rembourser : toute votre marge reste pour vous.', 'Sans dette, chaque euro mis de côté travaille pour vos projets.', null, null, null, null);

            return ['key' => 'debt', 'label' => 'Endettement', 'weight' => 15, 'score' => 100, 'summary' => 'Aucun crédit perso'];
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
            $done = $f['spend'] > 0 && $f['liquid'] >= $f['spend'] * self::SAFETY_MONTHS;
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
        $rows = $this->stats->byCategory('perso', $from, $to);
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
            $top = $rows->filter(fn ($r) => $r['id'] !== null && self::kindOf($r['name']) === 'wants')->first();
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
        if ($f['pro_expense'] > 0) {
            $months = $f['pro_cash'] / $f['pro_expense'];
            $scores[] = (int) round(min(100, $months / self::PRO_CUSHION_MONTHS * 100));
            if ($months < 1) {
                $this->add($advice, 'pro_cash', 'warning', 'Trésorerie pro : '.$this->months($months).' de dépenses',
                    'Vos comptes pro ont '.$this->m($f['pro_cash']).' pour '.$this->m($f['pro_expense']).' de dépenses pro par mois. Un artisan devrait garder '.self::PRO_CUSHION_MONTHS.' mois de dépenses d\'avance.',
                    'Les matériaux se paient avant que le client ne règle : sans avance, chaque gros chantier met la trésorerie sous tension.',
                    'Demandez un acompte (30 % à la signature) sur les prochains devis.', null, null, null);
            } elseif ($months >= self::PRO_CUSHION_MONTHS) {
                $this->add($advice, 'pro_cash', 'success', 'Trésorerie pro confortable',
                    $this->m($f['pro_cash']).' sur les comptes pro, soit '.$this->months($months).' de dépenses pro.', 'Vous pouvez avancer les matériaux d\'un gros chantier sans stress.', null, null, null, null);
            }
        }

        // Rentrées pro irrégulières : se verser un montant fixe chaque mois.
        $monthly = array_slice($this->stats->monthly('pro', 13), 0, 12);
        $active = array_values(array_filter($monthly, fn ($m) => $m['income'] > 0 || $m['expense'] > 0));
        if (count($active) >= 3 && $f['spend'] > 0) {
            // Ce que l'activité dégage (encaissé − dépensé) face à ce dont vous avez besoin pour vivre.
            $net = (int) round(array_sum(array_column($active, 'net')) / count($active));
            $scores[] = $net >= $f['spend'] ? 100 : ($net > 0 ? 40 : 0);
            if ($net < $f['spend']) {
                $this->add($advice, 'pro_margin', $net <= 0 ? 'danger' : 'warning', 'L\'activité ne couvre pas vos dépenses perso',
                    'Sur '.count($active).' mois, votre activité dégage en moyenne '.$this->m($net).' par mois (encaissé − dépensé côté pro), pour '.$this->m($f['spend']).' de dépenses perso par mois.',
                    'Si la différence est prise sur la trésorerie ou l\'épargne, elle s\'épuise : il faut soit plus de chantiers ou des prix plus hauts, soit moins de dépenses perso.',
                    'Revoyez vos prix (marge sur les matériaux, taux horaire) sur les prochains devis.', ($f['spend'] - $net) * 12, route('tags.index'), 'Chantiers et projets');
            }
        }
        if (count($active) >= 4) {
            $incomes = array_column($active, 'income');
            $mean = array_sum($incomes) / count($incomes);
            $sd = sqrt(array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $incomes)) / count($incomes));
            if ($mean > 0 && $sd / $mean > 0.35) {
                $salary = self::roundUp($f['spend'] * 1.1, 10000);
                $this->add($advice, 'smoothing', 'info', 'Rentrées pro irrégulières : versez-vous un fixe',
                    'Vos encaissements varient de '.$this->m((int) min($incomes)).' à '.$this->m((int) max($incomes)).' par mois. '
                        .'Versez-vous chaque mois le même montant du compte pro vers le compte perso, par exemple '.$this->m($salary).' (vos dépenses perso + 10 % d\'épargne), et laissez le reste sur le compte pro.',
                    'Les bons mois paient les mois creux : avec un « salaire » fixe, le budget perso ne dépend plus du calendrier des chantiers.',
                    'Programmez un virement fixe pro → perso le même jour chaque mois.', null, route('recurrings.index'), 'Fixes');
            }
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
            if ($pending >= 3) {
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
            'summary' => $f['pro_expense'] > 0 ? $this->months($f['pro_cash'] / $f['pro_expense']).' de trésorerie' : 'Encaissements suivis'];
    }

    // ---- Conseils hors note ----

    private function subscriptionsAdvice(Collection $advice): void
    {
        $recurring = MoneyRecurring::query()->where('active', true)->whereNull('to_account_id')->where('amount', '<', 0)->with('category')->get()
            ->filter(fn (MoneyRecurring $r) => $r->category && preg_match('/abonnement|telephone|internet|streaming/', self::plain($r->category->name)));
        $yearly = (int) -$recurring->sum(fn (MoneyRecurring $r) => $r->monthlyAmount()) * 12;
        $found = $this->subscriptions->count();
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
        $excess = $f['current'] - (int) round($f['spend'] * 1.5);
        if ($excess < 100000) {
            return;
        }
        $safetyGap = max(0, $f['spend'] * self::SAFETY_MONTHS - $f['liquid']);
        if ($safetyGap > 0) {
            $move = self::roundUp(min($excess, $safetyGap), 10000);
            $this->add($advice, 'idle', 'info', $this->m($move).' à placer sur un livret',
                'Votre compte courant perso a '.$this->m($f['current']).', bien plus que le mois et demi de dépenses utile au quotidien. Placé sur un livret, cet argent compte pour votre épargne de précaution et rapporte des intérêts.',
                'Sur un compte courant, l\'argent ne rapporte rien et perd de la valeur avec l\'inflation.', 'Virez '.$this->m($move).' vers votre livret.', null, route('accounts.index'), 'Comptes');
        } else {
            $this->add($advice, 'idle', 'info', $this->m(self::roundUp($excess, 10000)).' dorment sur le compte courant',
                'Votre épargne de précaution est faite et le compte courant garde '.$this->m($excess).' de plus que le nécessaire.',
                'Pour un projet à plus de 5 ans, un placement à long terme (assurance-vie, PEA, PER) a toutes les chances de faire mieux qu\'un livret. Prenez conseil auprès d\'un professionnel agréé avant d\'investir.',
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
        if ($f['spend'] > 0 && $f['liquid'] >= $f['spend'] * self::SAFETY_MONTHS && $investments->where('kind', 'retraite')->isEmpty() && $investments->where('kind', 'assurance_vie')->isEmpty()) {
            $this->add($advice, 'retirement', 'info', 'Pensez à votre retraite',
                'Votre épargne de précaution est faite, mais aucun compte d\'épargne retraite ou d\'assurance-vie n\'est suivi dans l\'app.',
                'La retraite d\'un artisan est souvent modeste : commencer tôt, même avec de petits versements réguliers, change beaucoup sur 20 ans.',
                'Renseignez-vous sur un PER ou une assurance-vie auprès d\'un conseiller agréé.', null, route('accounts.index'), 'Comptes');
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
        $last = MoneyTransaction::query()->whereIn('source', ['import', 'manual', 'devis'])->whereDate('occurred_on', '<=', today())->max('occurred_on');
        if ($last === null) {
            $this->add($advice, 'start', 'warning', 'Importez vos relevés pour commencer',
                'Le conseiller a besoin d\'au moins un mois de mouvements pour faire votre bilan.', 'Les conseils viennent de vos vrais chiffres : plus il y a d\'historique (3 mois idéalement), plus ils sont justes.',
                'Importez les relevés PDF des 3 derniers mois de chaque compte.', null, route('import.create'), 'Importer un relevé');

            return;
        }
        if (Carbon::parse($last)->lt(today()->subDays(21))) {
            $this->add($advice, 'stale', 'info', 'Derniers mouvements le '.Carbon::parse($last)->format('d/m'),
                'Rien n\'a été importé ou noté depuis : le bilan risque de ne pas refléter la situation actuelle.', 'Un bilan à jour, c\'est un relevé importé chaque mois.',
                'Importez votre dernier relevé.', null, route('import.create'), 'Importer un relevé');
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
        return (int) (ceil($cents / $step) * $step);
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
            return $months < 0.1 ? 'moins d\'une semaine' : number_format($months, 1, ',', ' ').' mois';
        }

        return number_format($months, $months >= 9.95 ? 0 : 1, ',', ' ').' mois';
    }

    /**
     * Un conseil. Le titre et le texte sont du HTML déjà échappé ; pourquoi et action aussi.
     */
    private function add(Collection $advice, string $key, string $level, string $title, string $text, string $why, ?string $action, ?int $gain, ?string $url, ?string $link): void
    {
        $advice->push(compact('key', 'level', 'title', 'text', 'why', 'action', 'gain', 'url', 'link'));
    }
}
