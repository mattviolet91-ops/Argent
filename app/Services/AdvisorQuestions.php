<?php

namespace App\Services;

use App\Models\MoneyCategory;
use App\Models\MoneyGoal;
use App\Models\MoneyRecurring;
use App\Models\MoneyTransaction;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Les questions du conseiller, une à la fois : d'abord ce qui fausse les chiffres (virements
 * entre ses comptes, opérations exceptionnelles), puis l'essentiel de la situation, puis en
 * alternance ce que les relevés ne disent pas (dépense sans catégorie, abonnement, mois
 * faible) et le reste du profil. Chaque réponse change un chiffre ou un conseil.
 * Les textes sont du HTML déjà échappé, sauf les choix (options), en texte simple.
 */
class AdvisorQuestions
{
    /** Questions du profil : [titre, à quoi sert la réponse]. Les premières (CORE) passent devant. */
    private const PROFILE = [
        'status' => ['Quel est votre statut ?', 'Les seuils à surveiller et l\'épargne à viser en dépendent.'],
        'income' => ['Comment sont vos rentrées d\'argent ?', 'Plus elles varient, plus il faut de réserve.'],
        'pay' => ['Comment vous payez-vous ?', 'C\'est ce qui rend vos fins de mois prévisibles, ou non.'],
        'priority' => ['Qu\'est-ce qui compte le plus pour vous en ce moment ?', 'Je mets devant les conseils qui y répondent.'],
        'low_months' => ['Quels sont vos mois creux ?', 'Ceux où vous avez peu de chantiers, chaque année. Je vous aide à les préparer.'],
        'workload' => ['Combien de temps de travail avez-vous devant vous ?', 'Les chantiers déjà signés. Carnet court : je garde plus d\'avance sur le compte pro. Je vous repose la question tous les mois et demi.'],
        'deposit' => ['Demandez-vous un acompte à la commande ?', 'C\'est ce qui paie les matériaux avant la fin du chantier.'],
        'minimum' => ['Combien vous faut-il au minimum pour vivre un mois ?', null],
        'other_credits' => ['Avez-vous des crédits qui ne sont pas dans l\'app ?', 'Le total des mensualités par mois (logement, voiture, conso). Sans lui, je ne peux pas calculer votre endettement.'],
        'decennial' => ['Avez-vous une assurance décennale à jour ?', 'Elle est obligatoire pour les travaux de toiture.'],
        'clients_pay' => ['En combien de temps vos clients vous paient-ils ?', 'S\'ils paient tard, il faut plus d\'avance.'],
        'household' => ['Qui vit de vos rentrées ?', 'L\'épargne à viser en dépend.'],
        'partner' => ['Si vos rentrées s\'arrêtaient, l\'autre revenu du foyer suffirait-il ?', 'Si oui, votre épargne de précaution peut être plus petite.'],
        'children' => ['Combien d\'enfants avez-vous à charge ?', null],
        'activity' => ['Que facturez-vous à vos clients ?', 'Les seuils de TVA et du régime ne sont pas les mêmes.'],
        'vat' => ['Facturez-vous la TVA ?', 'Si vous n\'en facturez pas, je surveille le seuil pour vous.'],
        'prices' => ['Quand avez-vous augmenté vos prix pour la dernière fois ?', 'Je calcule ce qu\'une hausse vous rapporterait.'],
        'margin' => ['Savez-vous ce que chaque chantier vous rapporte, frais déduits ?', 'Un chantier peut remplir le compte sans rien vous laisser.'],
        'big_expense' => ['Une grosse dépense vous attend dans les 6 mois ?', 'Outillage, réparation, voyage, travaux… Environ combien ? Je l\'étale pour qu\'elle ne fasse pas mal.'],
        'projects' => ['Quels sont vos projets ?', 'Plusieurs choix possibles. On les chiffre ensuite ensemble.'],
        'outside' => ['Avez-vous de l\'épargne ailleurs ?', 'Livrets ou comptes que vous ne suivez pas dans l\'app : ils comptent pour votre réserve.'],
        'housing' => ['Et votre logement ?', null],
        'protection' => ['Si vous ne pouvez plus travailler (accident, maladie), êtes-vous couvert ?', 'Une prévoyance verse un revenu pendant l\'arrêt.'],
        'protection_wait' => ['À partir de quand votre prévoyance vous paie-t-elle ?', 'C\'est la « franchise », écrite sur le contrat : jusque-là, c\'est votre épargne qui paie.'],
        'contracts' => ['Quand avez-vous comparé vos assurances, énergie et téléphone ?', 'Ce sont souvent les économies les plus faciles.'],
        'age' => ['Quel âge avez-vous ?', 'Pour savoir combien de temps votre argent peut travailler avant la retraite.'],
        'retirement' => ['Avez-vous commencé à préparer votre retraite ?', null],
        'risk' => ['Pour placer de l\'argent, vous êtes plutôt… ?', 'Je n\'évoque que des placements qui vous conviennent.'],
    ];

    /** L'essentiel, demandé avant tout le reste. */
    private const CORE = ['status', 'income', 'pay', 'priority'];

    /** Opération inhabituelle : au moins ce montant, et cette part des dépenses (ou rentrées) d'un mois. */
    private const UNUSUAL_EXPENSE = 30000;

    private const UNUSUAL_INCOME = 50000;

    private const UNUSUAL_SHARE = 0.35;

    /** Dépenses sans catégorie chez un même commerçant : au moins ce total pour poser la question. */
    private const UNCATEGORIZED_MIN = 4000;

    /** Poste « envies » sans budget : au moins ce montant par mois. */
    private const BUDGET_MIN = 5000;

    /** Délais proposés pour un projet, en mois. */
    private const DELAYS = [6 => 'Dans 6 mois', 12 => 'Dans 1 an', 24 => 'Dans 2 ans', 36 => 'Dans 3 ans', 60 => 'Dans 5 ans'];

    public function __construct(
        private readonly AdvisorProfile $profile,
        private readonly AdvisorMemory $memory,
        private readonly MoneyOwnTransfers $transfers,
        private readonly MoneyImportService $importer,
        private readonly MoneySubscriptionService $subscriptions,
    ) {}

    /**
     * Toutes les questions en attente, la plus utile d'abord.
     *
     * @param  array<string, mixed>  $report  le bilan (chiffres et période)
     * @return Collection<int, array{key: string, title: string, help: ?string, options: array<int|string, string>, type: string}> type : choice (un bouton), multi (cases à cocher) ou amount (un montant)
     */
    public function pending(array $report): Collection
    {
        $open = fn (Collection $questions) => $questions->reject(fn ($q) => $this->memory->skipped($q['key']))->map(fn ($q) => $q + ['type' => 'choice', 'compact' => false])->values();
        [$core, $rest] = $open($this->profileQuestions($report))->partition(fn ($q) => in_array(explode(':', $q['key'])[1], self::CORE, true));
        $figures = $open($this->monthlyQuestion($report)->concat($this->categoryQuestions($report))->concat($this->subscriptionQuestions())->concat($this->budgetQuestion($report)));

        // Un coup les relevés, un coup le profil : ni l'un ni l'autre ne lasse.
        [$first, $second] = ($this->memory->get('last')[0] ?? null) === 'figures' ? [$rest->values(), $figures] : [$figures, $rest->values()];
        $mixed = collect();
        for ($i = 0; $i < max($first->count(), $second->count()); $i++) {
            $mixed->push($first->get($i), $second->get($i));
        }

        return $open($this->transferQuestions())->concat($open($this->unusualQuestions($report)))->concat($core)
            ->concat($open($this->planQuestions($report)))->concat($mixed->filter())->values();
    }

    /**
     * Enregistre une réponse ; le message à afficher, ou null si la question n'existe plus.
     *
     * @param  array{choices?: array<int, mixed>, montant?: ?string}  $input  cases cochées ou montant tapé
     *
     * @throws ValidationException montant illisible
     */
    public function answer(array $report, string $key, string $value, array $input = []): ?string
    {
        $question = $this->pending($report)->firstWhere('key', $key);
        if (! $question) {
            return null;
        }
        [$type, $id] = explode(':', $key, 2);
        if ($value !== 'skip' && $question['type'] === 'choice' && ! array_key_exists($value, $question['options'])) {
            return null;
        }
        $given = match (true) {
            $value === 'skip' || $question['type'] === 'choice' => $value,
            $question['type'] === 'multi' => $value === 'none' ? [] : array_values(array_intersect(array_map('strval', array_keys($question['options'])), array_map('strval', array_filter((array) ($input['choices'] ?? []), 'is_scalar')))),
            default => $value === 'none' && $question['none'] !== null ? 0 : $this->typedAmount($input['montant'] ?? null, $question['none'] === null || $type === 'plan'),
        };
        $this->memory->put('last', [in_array($type, ['month', 'category', 'subscription', 'recurring', 'budget'], true) ? 'figures' : 'profile']);
        if ($value === 'skip') {
            $this->memory->skip($key);

            return 'D\'accord, je vous reposerai la question plus tard.';
        }

        return match ($type) {
            'transfer' => $this->answerTransfer($id, $value),
            'unusual' => $this->answerUnusual((int) $id, $value),
            'month' => $this->answerMonth($id, $value),
            'category' => $this->answerCategory((int) $id, $value),
            'subscription' => $this->answerSubscription($id, $value),
            'recurring' => $this->answerRecurring((int) $id, $value),
            'budget' => $this->answerBudget($report, (int) $id, $value),
            'plan' => $this->answerPlan($id, $given),
            default => $this->answerProfile($id, $given),
        };
    }

    // ---- Réponses ----

    /** Montant tapé, en centimes ; une phrase d'aide s'il est illisible. */
    private function typedAmount(?string $text, bool $positive): int
    {
        $amount = Money::parse($text);
        if ($amount === null || $amount < 0 || ($positive && $amount === 0) || $amount > 1_000_000_000) {
            throw ValidationException::withMessages(['montant' => 'Tapez un montant en euros (ex. 1 500).'])->redirectTo(route('advisor').'#question');
        }

        return $amount;
    }

    /** @param string|int|list<string> $value */
    private function answerProfile(string $id, string|int|array $value): string
    {
        if ($id === 'low_months') {
            $value = array_map('intval', (array) $value);
        }
        $this->profile->set($id, $value);

        return 'Merci, mes conseils en tiennent compte.';
    }

    private function answerTransfer(string $id, string $value): string
    {
        if ($value === 'yes') {
            $count = $this->transfers->confirm($id);

            return $count > 1 ? 'Noté : ces '.$count.' virements ne comptent plus comme des dépenses ni des revenus.' : 'Noté : ce virement ne compte plus comme une dépense ni un revenu.';
        }
        $this->transfers->refuse($id);

        return 'Noté : je les compte comme de vraies opérations.';
    }

    private function answerUnusual(int $id, string $value): string
    {
        $this->memory->add($value === 'once' ? 'exceptional' : 'usual', [$id]);

        return $value === 'once' ? 'Noté : je la mets à part pour calculer vos moyennes.' : 'Noté : je la compte dans votre mois normal.';
    }

    /** Pourquoi ce mois a été faible. */
    private function answerMonth(string $month, string $value): string
    {
        $this->memory->put('months', array_slice([$month => $value] + $this->memory->get('months'), 0, 24, true));
        if ($value !== 'season') {
            return 'Merci, mes conseils en tiennent compte.';
        }
        $number = (int) substr($month, 5);
        $months = array_values(array_unique([...$this->profile->lowMonths(), $number]));
        sort($months);
        $this->profile->set('low_months', $months);

        return 'Noté : '.AdvisorProfile::MONTHS[$number].' fait partie de vos mois creux, je vous aiderai à le préparer.';
    }

    /** Range toutes les dépenses sans catégorie de ce commerçant, et le retient pour les prochains relevés. */
    private function answerCategory(int $id, string $value): ?string
    {
        $sample = MoneyTransaction::query()->find($id);
        if (! $sample) {
            return null;
        }
        $rows = $this->uncategorized()->with('account')->get()->filter(fn ($t) => $this->merchant($t->label) === $this->merchant($sample->label));
        $count = $rows->count().' opération'.($rows->count() > 1 ? 's' : '');
        if ($value === 'pro') {
            MoneyTransaction::query()->whereKey($rows->pluck('id'))->update(['scope' => 'pro']);
            $this->importer->learnScope($sample->label, 'pro');

            return 'Noté : '.$count.' en pro. Je le retiens pour vos prochains relevés.';
        }
        $category = MoneyCategory::query()->findOrFail((int) $value);
        foreach ($rows as $t) {
            // Compte mixte pas encore classé : une catégorie perso dit aussi que c'est perso.
            $t->update(['category_id' => $category->id] + ($t->scope === null && $t->account?->mixed && $category->scope === 'perso' ? ['scope' => 'perso'] : []));
        }
        $this->importer->learn($sample->label, $category->id);

        return 'Noté : '.$count.' en « '.$category->name.' ». Je le retiens pour vos prochains relevés.';
    }

    private function answerSubscription(string $hash, string $value): ?string
    {
        $found = $this->subscriptions->suggestions()->first(fn ($s) => self::hash($s['key']) === $hash);
        if (! $found) {
            return null;
        }
        if ($value === 'no') {
            $this->subscriptions->dismiss($found['key']);

            return 'Noté : je n\'en parle plus.';
        }
        if ($value === 'cancel') {
            $this->memory->add('cancel', [$found['key']]);

            return 'Noté : je vous le rappelle dans vos conseils tant qu\'il est prélevé.';
        }
        $fixed = MoneyRecurring::query()->create([
            'label' => $found['label'], 'amount' => $found['amount'], 'account_id' => $found['account']->id, 'category_id' => $found['category_id'],
            'frequency' => $found['frequency'], 'next_on' => $found['next_on'], 'active' => true,
        ]);

        // Il vient de dire qu'il le garde : ne pas redemander avant un an.
        $this->memory->put('used', [$fixed->id => today()->toDateString()] + $this->memory->get('used'));

        return 'Noté : « '.$found['label'].' » est dans vos Fixes, je le prévois chaque fois.';
    }

    private function answerRecurring(int $id, string $value): string
    {
        $this->memory->put('used', [$id => today()->toDateString()] + $this->memory->get('used'));
        if ($value !== 'used') {
            $this->memory->add('cancel_fixed', [$id]);
        }

        return $value === 'used' ? 'Parfait, on le garde.' : 'Noté : je vous le rappelle dans vos conseils tant qu\'il est dans vos Fixes.';
    }

    private function answerBudget(array $report, int $id, string $value): ?string
    {
        $row = collect($report['figures']['wants'])->firstWhere('id', $id);
        $this->memory->add('wants_ok', [$id]);
        if ($value === 'ok' || ! $row) {
            return 'Noté : c\'est votre choix, je n\'insiste pas sur ce poste.';
        }
        MoneyCategory::query()->whereKey($id)->update(['monthly_budget' => self::cut($row['monthly'], (int) $value)]);

        return 'Budget « '.$row['name'].' » fixé : l\'app vous prévient à 80 % et à 100 %.';
    }

    /** Un projet : son montant, puis son échéance, puis l'objectif. */
    private function answerPlan(string $project, string|int|array $value): string
    {
        $plans = (array) $this->profile->get('plans', []);
        $plan = (array) ($plans[$project] ?? []);
        $message = 'Noté.';
        if (! isset($plan['amount'])) {
            $plan['amount'] = (int) $value;
        } elseif (! isset($plan['months'])) {
            $plan = ['months' => (int) $value, 'at' => today()->toDateString()] + $plan;
        } elseif ($value === 'longer') {
            unset($plan['months'], $plan['at']);
            $message = 'D\'accord, choisissez un délai plus long.';
        } else {
            $plan['goal'] = $value;
            if ($value === 'yes') {
                [$name, $icon] = AdvisorProfile::PLANS[$project];
                MoneyGoal::query()->create(['name' => $name, 'icon' => $icon, 'kind' => 'epargne', 'target' => $plan['amount'], 'scope' => 'all',
                    'deadline' => today()->addMonthsNoOverflow($plan['months']), 'saved' => 0]);
                $message = 'Objectif « '.$name.' » créé : je suis son avancement avec vous.';
            }
        }
        $this->profile->set('plans', [$project => $plan] + $plans);

        return $message;
    }

    // ---- Questions tirées des relevés ----

    /** « Ces 3 sorties du compte pro et ces 3 entrées sur le compte perso sont vos virements ? » */
    private function transferQuestions(): Collection
    {
        return $this->transfers->groups()->map(function ($group, $id) {
            $pairs = $group['pairs'];
            $count = $pairs->count();
            $last = $pairs->last();
            $list = $pairs->reverse()->take(3)->map(fn ($p) => self::m($p['amount']).' le '.Carbon::parse($p['date'])->format('d/m'))->implode(', ');

            return [
                'key' => 'transfer:'.$id,
                'title' => $count > 1
                    ? 'Ces '.$count.' opérations sont-elles vos virements de « '.e($group['from']->name).' » vers « '.e($group['to']->name).' » ?'
                    : 'Ces '.self::m($last['amount']).' sortis de « '.e($group['from']->name).' » et arrivés sur « '.e($group['to']->name).' », c\'est votre virement ?',
                'help' => ucfirst($list).($count > 3 ? '…' : '').'. Même montant, à quelques jours d\'écart : comptés comme dépenses et revenus, ils faussent vos totaux dans toute l\'app.',
                'options' => ['yes' => $count > 1 ? 'Oui, ce sont mes virements' : 'Oui, c\'est mon virement', 'no' => 'Non, rien à voir'],
            ];
        })->values();
    }

    /** Grosse opération perso qui ne ressemble à aucune autre : dans la moyenne, ou à part ? */
    private function unusualQuestions(array $report): Collection
    {
        $f = $report['figures'];
        if ($report['months'] < 2) {
            return collect();
        }
        $known = array_map('intval', [...$this->memory->get('exceptional'), ...$this->memory->get('usual'), ...$this->transfers->pairs()->flatMap(fn ($p) => [$p['out'], $p['in']])]);
        $rows = MoneyTransaction::query()->real()->inScope('perso')->whereNull('recurring_id')->whereNull('claim')
            ->betweenDates($report['from'], today())->whereNotIn('money_transactions.id', $known)
            ->where(fn ($q) => $q->where('amount', '<=', -max(self::UNUSUAL_EXPENSE, (int) ($f['spend'] * self::UNUSUAL_SHARE)))
                ->orWhere('amount', '>=', max(self::UNUSUAL_INCOME, (int) ($f['inflow'] * self::UNUSUAL_SHARE))))
            ->latest('occurred_on')->latest('id')->limit(30)->get(['id', 'label', 'amount', 'occurred_on']);
        if ($rows->isEmpty()) {
            return collect();
        }
        // Déjà vue un autre mois (loyer, salaire…) : ce n'est pas exceptionnel.
        $seen = [];
        foreach (MoneyTransaction::query()->real()->inScope('perso')->whereDate('occurred_on', '>=', today()->subYearNoOverflow())->toBase()->get(['label', 'amount', 'occurred_on']) as $t) {
            $seen[($t->amount > 0 ? '+' : '-').($this->importer->keyword($t->label) ?? $t->label)][substr((string) $t->occurred_on, 0, 7)] = true;
        }

        return $rows->filter(fn ($t) => count($seen[($t->amount > 0 ? '+' : '-').($this->importer->keyword($t->label) ?? $t->label)] ?? []) < 2)
            ->take(3)->map(fn ($t) => [
                'key' => 'unusual:'.$t->id,
                'title' => '« '.e($t->label).' », '.self::m(abs($t->amount)).' le '.$t->occurred_on->format('d/m').' : '.($t->amount < 0 ? 'dépense exceptionnelle ?' : 'rentrée exceptionnelle ?'),
                'help' => 'Si elle ne reviendra pas, je la mets à part : votre mois normal sera plus juste.',
                'options' => ['once' => 'Oui, exceptionnelle', 'usual' => 'Non, elle reviendra'],
            ])->values();
    }

    /** « En octobre, vous avez encaissé bien moins que d'habitude : pourquoi ? » */
    private function monthlyQuestion(array $report): Collection
    {
        $months = $report['pro_months'];
        $last = array_pop($months);
        $others = array_filter($months, fn ($m) => $m['income'] > 0 || $m['expense'] > 0);
        if (! $this->profile->independent() || $last === null || count($others) < 3) {
            return collect();
        }
        $usual = intdiv(array_sum(array_column($others, 'income')), count($others));
        $key = today()->startOfMonth()->subMonthNoOverflow()->format('Y-m');
        if ($usual < 50000 || $last['income'] >= $usual * 0.6 || in_array($last['month'], $this->profile->lowMonths(), true) || isset($this->memory->get('months')[$key])) {
            return collect();
        }

        return collect([[
            'key' => 'month:'.$key,
            'title' => ucfirst(AdvisorProfile::MONTHS[$last['month']]).' : '.self::m($last['income']).' encaissés, contre '.self::m($usual).' d\'habitude. Que s\'est-il passé ?',
            'help' => 'Le conseil n\'est pas le même selon la raison.',
            'options' => ['season' => 'C\'est ma période creuse', 'late' => 'Des clients n\'ont pas encore payé', 'less' => 'J\'ai eu moins de chantiers', 'off' => 'J\'étais en congés ou en arrêt', 'other' => 'Autre chose'],
        ]]);
    }

    /** « LECLERC, 4 fois, 320 € : c'est quoi ? » : les plus grosses dépenses perso sans catégorie. */
    private function categoryQuestions(array $report): Collection
    {
        $groups = $this->uncategorized()->whereDate('occurred_on', '>=', $report['from'])->get()
            ->groupBy(fn (MoneyTransaction $t) => $this->merchant($t->label))
            ->filter(fn (Collection $g) => -$g->sum('amount') >= self::UNCATEGORIZED_MIN)
            ->sortBy(fn (Collection $g) => $g->sum('amount'))->take(3);
        if ($groups->isEmpty()) {
            return collect();
        }
        $options = MoneyCategory::query()->active()->where('type', 'expense')->where('scope', '!=', 'pro')->ordered()->pluck('name', 'id')->all()
            + ($this->profile->independent() ? ['pro' => 'C\'est pour le travail'] : []);

        return $groups->map(function (Collection $g) use ($options) {
            $t = $g->first();

            return [
                'key' => 'category:'.$t->id,
                'title' => '« '.e($t->label).' », '.($g->count() > 1 ? $g->count().' fois, '.self::m((int) -$g->sum('amount')).' en tout' : self::m(-$t->amount).' le '.$t->occurred_on->format('d/m')).' : c\'est quoi ?',
                'help' => 'Sans catégorie, je ne sais pas si c\'est de l\'essentiel ou du plaisir. Je le retiens pour vos prochains relevés.',
                'options' => $options, 'compact' => true,
            ];
        })->values();
    }

    /** Dépenses perso sans catégorie, les plus récentes d'abord (hors virements entre ses comptes). */
    private function uncategorized(): Builder
    {
        return MoneyTransaction::query()->real()->inScope('perso')->where('amount', '<', 0)->whereNull('category_id')->whereNull('claim')
            ->whereDate('occurred_on', '<=', today())->whereNotIn('money_transactions.id', $this->transfers->pairs()->flatMap(fn ($p) => [$p['out'], $p['in']]))
            ->latest('occurred_on')->latest('id');
    }

    private function merchant(string $label): string
    {
        return $this->importer->keyword($label) ?? $label;
    }

    /** Prélèvements repérés dans les relevés, puis abonnements des Fixes : encore utiles ? */
    private function subscriptionQuestions(): Collection
    {
        $cancelled = $this->memory->get('cancel');
        $names = MoneyCategory::query()->pluck('name', 'id');
        // Achats de chantier (matériaux, location…) : réguliers parfois, mais pas des dépenses fixes.
        $work = MoneyCategory::query()->where('scope', 'pro')->pluck('id')->all();
        $found = $this->subscriptions->count() === 0 ? collect() : $this->subscriptions->suggestions()
            ->reject(fn ($s) => in_array($s['key'], $cancelled, true) || in_array($s['category_id'], $work, true))->take(2)->map(function ($s) use ($names) {
                // Loyer, assurance, matériaux… : on ne propose pas de les arrêter, seulement de les prévoir.
                $needed = $s['category_id'] !== null && MoneyAdvisorService::kindOf($names[$s['category_id']] ?? '') !== 'wants';
                $about = '« '.e($s['label']).' » : '.self::m(-$s['amount']).' '.Str::lower(MoneyRecurring::FREQUENCIES[$s['frequency']]).'. ';

                return [
                    'key' => 'subscription:'.self::hash($s['key']),
                    'title' => $about.($needed ? 'C\'est une dépense fixe ?' : 'Vous le gardez ?'),
                    'help' => $needed ? 'Si oui, je la prévois à chaque échéance et je vous préviens avant un découvert.' : 'Vu '.$s['count'].' fois dans vos relevés, soit '.self::m(-$s['monthly'] * 12).' par an.',
                    'options' => $needed ? ['keep' => 'Oui, à prévoir', 'no' => 'Non, le montant change'] : ['keep' => 'Oui, je le garde', 'cancel' => 'Non, je veux l\'arrêter', 'no' => 'Ce n\'est pas un abonnement'],
                ];
            });
        $used = $this->memory->get('used');
        $fixed = MoneyRecurring::query()->where('active', true)->whereNull('to_account_id')->where('amount', '<', 0)->with('category')->orderBy('amount')->get()
            ->filter(fn (MoneyRecurring $r) => $r->category && preg_match('/abonnement|loisir|streaming|sport/', Str::of($r->category->name)->ascii()->lower()->value())
                && ($used[$r->id] ?? '') < today()->subYearNoOverflow()->toDateString())
            ->take(2)->map(fn (MoneyRecurring $r) => [
                'key' => 'recurring:'.$r->id,
                'title' => 'Vous servez-vous encore de « '.e($r->label).' » ?',
                'help' => self::m(-$r->monthlyAmount() * 12).' par an. Je vous le redemande une fois par an.',
                'options' => ['used' => 'Oui, souvent', 'rare' => 'Rarement', 'cancel' => 'Non, je veux l\'arrêter'],
            ]);

        return $found->concat($fixed)->values();
    }

    /** Le plus gros poste « envies » sans budget : le garder, ou le réduire un peu ? */
    private function budgetQuestion(array $report): Collection
    {
        $known = array_map('intval', $this->memory->get('wants_ok'));
        $row = collect($report['figures']['wants'])->first(fn ($r) => $r['monthly'] >= self::BUDGET_MIN && ! $r['budget'] && ! in_array($r['id'], $known, true));
        if (! $row || $report['months'] < 2) {
            return collect();
        }

        return collect([[
            'key' => 'budget:'.$row['id'],
            'title' => e($row['name']).' : '.self::m($row['monthly']).' par mois. Ça vous convient ?',
            'help' => 'En réduisant de 10 %, vous gardez '.self::m(($row['monthly'] - self::cut($row['monthly'], 10)) * 12).' par an ; de 20 %, '.self::m(($row['monthly'] - self::cut($row['monthly'], 20)) * 12).'. Je fixe le budget pour vous.',
            'options' => ['ok' => 'Oui, c\'est mon choix', '10' => 'Réduire de 10 %', '20' => 'Réduire de 20 %'],
        ]]);
    }

    /** Budget après une baisse de $percent %, arrondi à l'euro. */
    private static function cut(int $monthly, int $percent): int
    {
        return (int) round($monthly * (100 - $percent) / 10000) * 100;
    }

    // ---- Questions sur sa situation ----

    /** Un projet dit au conseiller : combien, pour quand, et je crée l'objectif ? */
    private function planQuestions(array $report): Collection
    {
        $plans = $this->profile->plans();
        $saved = $report['figures']['saved'];

        return collect(AdvisorProfile::PLANS)->only((array) $this->profile->get('projects', []))->map(function ($about, $project) use ($plans, $saved) {
            $plan = $plans[$project] ?? [];
            $question = ['key' => 'plan:'.$project];
            if (! isset($plan['amount'])) {
                return $question + ['type' => 'amount', 'none' => null, 'preset' => null, 'title' => e($about[2]), 'options' => [],
                    'help' => 'Un ordre de grandeur suffit : je calcule combien mettre de côté chaque mois.'];
            }
            if (! isset($plan['months'])) {
                return $question + ['title' => e($about[0]).', '.self::m($plan['amount']).' : pour quand ?', 'help' => null, 'options' => self::DELAYS];
            }
            if (isset($plan['goal'])) {
                return null;
            }
            $monthly = (int) (ceil($plan['amount'] / $plan['months'] / 1000) * 1000);

            return $question + [
                'title' => 'Je crée l\'objectif « '.e($about[0]).' » ? '.self::m($plan['amount']).' '.Str::lower(self::DELAYS[$plan['months']] ?? '').', soit '.self::m($monthly).' par mois.',
                'help' => match (true) {
                    $saved <= 0 => 'Aujourd\'hui, il ne vous reste rien en fin de mois : il faudra d\'abord dégager cette somme.',
                    $monthly > $saved => 'Il vous reste en moyenne '.self::m($saved).' par mois : un délai plus long serait plus réaliste.',
                    default => 'Il vous reste en moyenne '.self::m($saved).' par mois : c\'est faisable.',
                },
                'options' => ['yes' => 'Oui, créez-le', 'longer' => 'Changer le délai', 'no' => 'Non merci'],
            ];
        })->filter()->values();
    }

    private function profileQuestions(array $report): Collection
    {
        return collect(self::PROFILE)
            ->reject(fn ($q, $key) => ! $this->profile->applies($key) || $this->profile->get($key) !== null)
            ->map(function ($q, $key) use ($report) {
                $question = ['key' => 'profile:'.$key, 'title' => e($q[0]), 'help' => $q[1] === null ? null : e($q[1])];
                if ($key === 'low_months') {
                    $seen = $report['low_months_seen'];

                    return ['help' => $question['help'].($seen ? ' D\'après vos encaissements : '.AdvisorProfile::monthList($seen).'.' : '')] + $question
                        + ['type' => 'multi', 'options' => array_map('ucfirst', AdvisorProfile::MONTHS), 'preset' => $seen, 'none' => 'Aucun', 'compact' => true];
                }
                if (isset(AdvisorProfile::AMOUNTS[$key])) {
                    $needs = $report['figures']['needs'];

                    return ($key === 'minimum' ? ['help' => 'Loyer, courses, assurances, essence… sans les extras.'.($needs > 0 ? ' D\'après vos relevés, l\'essentiel fait environ '.self::m($needs).'.' : '')
                        .' Je m\'en sers pour vous garantir ce montant, même les mois faibles.'] : [])
                        + $question + ['type' => 'amount', 'options' => [], 'preset' => null, 'none' => AdvisorProfile::AMOUNTS[$key][2]];
                }
                [, , $options, $multiple] = AdvisorProfile::QUESTIONS[$key];

                return $question + ['options' => $options] + ($multiple ? ['type' => 'multi', 'preset' => [], 'none' => 'Rien pour l\'instant'] : []);
            })->values();
    }

    private static function hash(string $key): string
    {
        return substr(md5($key), 0, 12);
    }

    private static function m(int $cents): string
    {
        return '<span class="m-amt">'.e(Money::rounded($cents)).'</span>';
    }
}
