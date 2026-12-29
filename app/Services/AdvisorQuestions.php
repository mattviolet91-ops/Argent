<?php

namespace App\Services;

use App\Models\MoneyTransaction;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Les questions du conseiller, une à la fois : d'abord ce qui fausse les chiffres (virements
 * entre ses comptes, opérations exceptionnelles), puis ce qui lui manque pour bien conseiller.
 * Les textes sont du HTML déjà échappé.
 */
class AdvisorQuestions
{
    /** Questions du profil posées sur la page (les autres sont dans le questionnaire complet). */
    private const PROFILE = [
        'status' => ['Quel est votre statut ?', 'Les seuils à surveiller et l\'épargne à viser en dépendent.'],
        'income' => ['Comment sont vos rentrées d\'argent ?', 'Plus elles varient, plus il faut de réserve.'],
        'pay' => ['Comment vous payez-vous ?', 'C\'est ce qui rend vos fins de mois prévisibles, ou non.'],
        'activity' => ['Que facturez-vous à vos clients ?', 'Les seuils de TVA et du régime ne sont pas les mêmes.'],
        'vat' => ['Facturez-vous la TVA ?', 'Si vous n\'en facturez pas, je surveille le seuil pour vous.'],
        'household' => ['Qui vit de vos rentrées ?', null],
        'children' => ['Combien d\'enfants avez-vous à charge ?', null],
        'housing' => ['Et votre logement ?', null],
        'protection' => ['Si vous ne pouvez plus travailler (accident, maladie), êtes-vous couvert ?', 'Une prévoyance verse un revenu pendant l\'arrêt.'],
        'retirement' => ['Avez-vous commencé à préparer votre retraite ?', null],
        'risk' => ['Pour placer de l\'argent, vous êtes plutôt… ?', 'Je n\'évoque que des placements qui vous conviennent.'],
    ];

    /** Seulement pour un auto-entrepreneur. */
    private const MICRO_ONLY = ['activity', 'vat'];

    /** Opération inhabituelle : au moins ce montant, et cette part des dépenses (ou rentrées) d'un mois. */
    private const UNUSUAL_EXPENSE = 30000;

    private const UNUSUAL_INCOME = 50000;

    private const UNUSUAL_SHARE = 0.35;

    public function __construct(
        private readonly AdvisorProfile $profile,
        private readonly AdvisorMemory $memory,
        private readonly MoneyOwnTransfers $transfers,
        private readonly MoneyImportService $importer,
    ) {}

    /**
     * Toutes les questions en attente, la plus utile d'abord.
     *
     * @param  array<string, mixed>  $report  le bilan (chiffres et période)
     * @return Collection<int, array{key: string, title: string, help: ?string, options: array<string, string>}>
     */
    public function pending(array $report): Collection
    {
        return $this->transferQuestions()->concat($this->unusualQuestions($report))->concat($this->profileQuestions())
            ->reject(fn ($q) => $this->memory->skipped($q['key']))->values();
    }

    /** Enregistre une réponse ; le message à afficher, ou null si la question n'existe plus. */
    public function answer(array $report, string $key, string $value): ?string
    {
        $question = $this->pending($report)->firstWhere('key', $key);
        if (! $question) {
            return null;
        }
        if ($value === 'skip') {
            $this->memory->skip($key);

            return 'D\'accord, je vous reposerai la question plus tard.';
        }
        if (! array_key_exists($value, $question['options'])) {
            return null;
        }
        [$type, $id] = explode(':', $key, 2);
        if ($type === 'transfer') {
            if ($value === 'yes') {
                $count = $this->transfers->confirm($id);

                return $count > 1 ? 'Noté : ces '.$count.' virements ne comptent plus comme des dépenses ni des revenus.' : 'Noté : ce virement ne compte plus comme une dépense ni un revenu.';
            }
            $this->transfers->refuse($id);

            return 'Noté : je les compte comme de vraies opérations.';
        }
        if ($type === 'unusual') {
            $this->memory->add($value === 'once' ? 'exceptional' : 'usual', [(int) $id]);

            return $value === 'once' ? 'Noté : je la mets à part pour calculer vos moyennes.' : 'Noté : je la compte dans votre mois normal.';
        }
        $this->profile->save([$id => $value] + $this->profile->answers());

        return 'Merci, mes conseils en tiennent compte.';
    }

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

    private function profileQuestions(): Collection
    {
        return collect(self::PROFILE)
            ->reject(fn ($q, $key) => $this->profile->get($key) !== null || (in_array($key, self::MICRO_ONLY, true) && ! $this->profile->micro()))
            ->map(fn ($q, $key) => ['key' => 'profile:'.$key, 'title' => e($q[0]), 'help' => $q[1] === null ? null : e($q[1]), 'options' => AdvisorProfile::QUESTIONS[$key][2]])->values();
    }

    private static function m(int $cents): string
    {
        return '<span class="m-amt">'.e(Money::rounded($cents)).'</span>';
    }
}
