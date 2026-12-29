<?php

namespace App\Services\Concerns;

use App\Models\MoneyRecurring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Les conseils qui viennent des réponses aux questions du conseiller : chantiers (acompte,
 * prix, carnet), assurance décennale, grosse dépense à venir, contrats à comparer,
 * abonnements à arrêter, mois faible. Sans réponse, pas de conseil : rien n'est supposé.
 */
trait AdvisesFromAnswers
{
    /** Conseils mis devant selon la priorité dite par la personne (début de leur clé). */
    private const PRIORITIES = [
        'month' => ['overdraft', 'low_', 'fees', 'saving', 'wants', 'budget', 'no_budget', 'smoothing', 'big_expense', 'separate', 'late_clients', 'trend'],
        'save' => ['safety', 'saving', 'autosave', 'idle', 'wants', 'cancel', 'subscriptions', 'contracts', 'low_months'],
        'project' => ['project', 'goal', 'saving', 'autosave', 'big_expense'],
        'earn' => ['pro_', 'prices', 'deposit', 'margin', 'workload', 'few_jobs', 'quotes', 'overdue', 'payment_terms', 'late_clients'],
        'clear' => ['classify', 'uncategorized', 'stale', 'separate', 'dedicated_account', 'claims', 'no_budget', 'margin', 'subscriptions'],
    ];

    private function isPriority(string $key): bool
    {
        $wanted = self::PRIORITIES[$this->profile->get('priority')] ?? [];

        return collect($wanted)->contains(fn (string $start) => str_starts_with($key, $start));
    }

    /** Acompte, délais de paiement, prix, marge et carnet de commandes. */
    private function work(array $f, Collection $advice): void
    {
        if (! $this->profile->independent()) {
            return;
        }
        $deposit = $this->profile->get('deposit');
        if (in_array($deposit, ['never', 'sometimes'], true)) {
            $part = (int) round($f['pro_income'] * 0.3);
            $this->add($advice, 'deposit', $deposit === 'never' ? 'warning' : 'info', $deposit === 'never' ? 'Demandez un acompte à la commande' : 'Demandez un acompte sur tous les chantiers',
                ($deposit === 'never' ? 'Vous n\'en demandez pas : c\'est vous qui avancez les matériaux.' : 'Vous n\'en demandez que parfois : le reste du temps, c\'est vous qui avancez les matériaux.')
                    .($part > 0 ? ' 30 % à la commande, sur vos encaissements moyens ('.$this->m($f['pro_income']).' par mois), c\'est '.$this->m($part).' reçus avant le chantier'.($f['pro_expense'] > 0 ? ', pour '.$this->m($f['pro_expense']).' de dépenses pro.' : '.') : ''),
                'Un client qui verse un acompte est engagé, et votre trésorerie ne porte plus le chantier. À savoir : pour un devis signé chez un particulier, aucun paiement, même un chèque, avant 7 jours (règle de la DGCCRF, sauf exceptions).',
                'Ajoutez « 30 % à la commande » à vos prochains devis.', null, null, null);
        }

        if ($this->profile->get('clients_pay') === 'late') {
            $this->add($advice, 'payment_terms', 'warning', 'Vos clients paient tard : raccourcissez le délai',
                'Des paiements à plus d\'un mois, c\'est du travail et des matériaux que vous financez. Je vise donc '.$this->profile->cushionMonths().' mois de dépenses pro d\'avance au lieu de '.self::PRO_CUSHION_MONTHS.'.',
                'Une facture sans date d\'échéance claire passe après les autres.',
                'Écrivez la date d\'échéance sur chaque facture, et relancez dès le lendemain.', null, null, null);
        }

        $workload = $this->profile->get('workload');
        $summary = (array) $this->settings->get('devis.summary', []);
        $devisUrl = rtrim((string) $this->settings->get('devis.url', ''), '/') ?: null;
        if ($workload === 'weeks') {
            $pending = (int) ($summary['pending_quotes'] ?? 0);
            $this->add($advice, 'workload', 'warning', 'Carnet de commandes court : remplissez-le maintenant',
                'Vous avez 2 semaines de travail signé ou moins.'
                    .($pending > 0 ? ' '.$pending.' devis envoyé'.($pending > 1 ? 's attendent' : ' attend').' une réponse ('.$this->m((int) ($summary['pending_amount'] ?? 0)).') : '.($pending > 1 ? 'vos prochains chantiers sont' : 'votre prochain chantier est').' peut-être là.' : '')
                    .($f['pro_cash'] !== null ? ' En attendant, je garde 2 mois de dépenses pro sur le compte au lieu d\'un.' : ''),
                'Entre un devis envoyé et un chantier payé, il se passe souvent plusieurs semaines : un trou dans le carnet se voit sur le compte bien plus tard.',
                $pending > 0 ? 'Rappelez aujourd\'hui les clients des devis en attente.' : 'Appelez 3 anciens clients (entretien, gouttières, démoussage) cette semaine.', null, $devisUrl, $devisUrl ? 'App de devis' : null);
        } elseif ($workload === 'full') {
            $this->add($advice, 'workload', 'success', 'Carnet plein pour plus de 3 mois', 'Vous avez du travail signé pour longtemps.', 'Avec un carnet plein, vous pouvez choisir vos chantiers et vos prix.', null, null, null, null);
        }

        $prices = $this->profile->get('prices');
        if (in_array($prices, ['old', 'never'], true) || ($workload === 'full' && $prices !== null)) {
            $gain = (int) round($f['pro_income'] * 12 * 0.05);
            $this->add($advice, 'prices', $prices === 'never' || $workload === 'full' ? 'warning' : 'info', 'Vos prix : le moment de les revoir',
                ($workload === 'full' ? 'Votre carnet est plein : c\'est le meilleur moment pour augmenter. ' : '')
                    .match ($prices) {
                        'never' => 'Vous ne les avez pas augmentés depuis plus de 2 ans. ',
                        'old' => 'Votre dernière hausse date d\'un ou deux ans. ',
                        default => '',
                    }
                .($gain > 0 ? '5 % de plus sur vos devis, à nombre de chantiers égal, c\'est environ '.$this->m($gain).' par an.' : ''),
                'Les matériaux, le carburant et les assurances augmentent : à prix fixe, c\'est votre part qui diminue.',
                'Ajoutez 5 % à vos prochains devis et regardez si les clients signent toujours.', $gain ?: null, null, null);
        }

        if (in_array($this->profile->get('margin'), ['rough', 'no'], true)) {
            $this->add($advice, 'margin', $this->profile->get('margin') === 'no' ? 'warning' : 'info', 'Sachez ce que chaque chantier vous rapporte',
                'Donnez le nom du chantier à ses frais (au moment d\'importer un relevé, ou sur chaque dépense) : l\'app calcule ce qu\'il vous a vraiment laissé.',
                'Deux chantiers au même prix peuvent rapporter du simple au double. Savoir lesquels permet de refuser les mauvais.',
                'Commencez par votre dernier chantier.', null, route('tags.index'), 'Chantiers et projets');
        }

        // Pourquoi le dernier mois a été faible.
        $reason = $this->memory->get('months')[today()->startOfMonth()->subMonthNoOverflow()->format('Y-m')] ?? null;
        if ($reason === 'late' && ! $advice->contains('key', 'overdue')) {
            $this->add($advice, 'late_clients', 'warning', 'Des clients ne vous ont pas encore payé',
                'C\'est ce qui a fait baisser le mois dernier. Cet argent est gagné : il reste à l\'encaisser.', 'Une facture relancée tôt se paie ; après 2 mois, les chances baissent nettement.',
                'Faites la liste de qui doit quoi, et appelez le plus gros montant en premier.', null, $devisUrl ?? route('loans.index'), $devisUrl ? 'App de devis' : 'Qui me doit quoi');
        } elseif ($reason === 'less' && ! $advice->contains('key', 'workload')) {
            $this->add($advice, 'few_jobs', 'warning', 'Moins de chantiers le mois dernier',
                'Un mois faible se rattrape en remplissant les suivants dès maintenant.', 'Le creux d\'aujourd\'hui se verra sur le compte dans un ou deux mois.',
                'Relancez les devis envoyés sans réponse et 3 anciens clients.', null, $devisUrl, $devisUrl ? 'App de devis' : null);
        }
    }

    /** Assurance décennale : obligatoire pour un couvreur, elle passe avant tout le reste. */
    private function decennial(Collection $advice): void
    {
        $answer = $this->profile->applies('decennial') ? $this->profile->get('decennial') : null;
        $why = 'Sans elle, un défaut de toiture dans les 10 ans est entièrement à votre charge. Le défaut d\'assurance est aussi un délit (jusqu\'à 6 mois de prison et 75 000 € d\'amende, code des assurances).';
        if ($answer === 'no') {
            $this->add($advice, 'decennial', 'danger', 'Assurance décennale : à prendre avant le prochain chantier',
                'Vous m\'avez dit ne pas en avoir. Elle est obligatoire pour les travaux de toiture, et l\'assureur doit figurer sur vos devis et factures.', $why,
                'Demandez 2 ou 3 devis de décennale avant d\'ouvrir un nouveau chantier.', null, null, null);
        } elseif ($answer === 'unknown') {
            $this->add($advice, 'decennial', 'warning', 'Vérifiez votre assurance décennale',
                'Retrouvez votre attestation et regardez deux choses : la date de fin, et que l\'activité « couverture » y figure bien.', $why,
                'Demandez l\'attestation de cette année à votre assureur, et joignez-la à vos devis.', null, null, null);
        }
    }

    /** Une grosse dépense annoncée : l'étaler, et voir si l'épargne la supporte. */
    private function bigExpense(array $f, Collection $advice): void
    {
        $amount = (int) $this->profile->get('big_expense', 0);
        if ($amount <= 0) {
            return;
        }
        $on = ($this->profile->answeredOn('big_expense') ?? today())->copy()->addMonthsNoOverflow(6);
        $months = max(1, (int) ceil(today()->floatDiffInMonths($on)));
        $monthly = self::roundUp($amount / $months);
        $left = $f['liquid'] - $amount;
        $goal = $f['spend'] * $this->profile->safetyMonths();
        if ($f['spend'] > 0 && $left >= $goal) {
            $this->add($advice, 'big_expense', 'success', 'Votre grosse dépense est déjà couverte',
                $this->m($amount).' prévus : votre épargne ('.$this->m($f['liquid']).') la paie sans toucher à votre réserve.', 'Prévoir une dépense évite le crédit à la dernière minute.', null, null, null, null);

            return;
        }
        $this->add($advice, 'big_expense', $left < 0 ? 'warning' : 'info', 'Préparez votre dépense de '.$this->m($amount),
            'Étalée jusqu\'en '.$on->locale('fr')->isoFormat('MMMM').', elle demande '.$this->m($monthly).' par mois.'
                .($left < 0 ? ' Votre épargne ('.$this->m($f['liquid']).') ne suffirait pas à la payer d\'un coup.'
                    : ($f['spend'] > 0 ? ' Prise d\'un coup sur l\'épargne, elle ferait passer votre réserve de '.$this->months($f['liquid'] / $f['spend']).' à '.$this->months($left / $f['spend']).' de dépenses.' : '')),
            'Une dépense prévue et étalée ne fait mal à aucun mois ; la même, oubliée, finit en découvert ou en crédit.',
            'Mettez '.$this->m($monthly).' de côté chaque mois, sur un livret à part.', null, route('goals.index'), 'Objectifs');
    }

    /** Assurances, énergie, téléphone : pas comparés depuis longtemps. */
    private function contracts(array $f, Collection $advice): void
    {
        $answer = $this->profile->get('contracts');
        if (! in_array($answer, ['old', 'never'], true)) {
            return;
        }
        $yearly = $f['contracts'] * 12;
        $gain = (int) round($yearly * 0.1);
        $this->add($advice, 'contracts', 'info', 'Comparez vos contrats cette année',
            'Vous n\'avez pas comparé vos assurances, énergie et téléphone depuis '.($answer === 'old' ? 'un an ou deux' : 'longtemps').'.'
                .($yearly > 0 ? ' Ils vous coûtent '.$this->m($yearly).' par an : 10 % de moins, c\'est '.$this->m($gain).' gardés chaque année.' : ''),
            'C\'est l\'économie la moins pénible : même service, moins cher, sans se priver.',
            'Commencez par le plus gros contrat : demandez un devis ailleurs, puis montrez-le à votre assureur actuel.', $gain ?: null, null, null);
    }

    /** Abonnements dont la personne ne veut plus, tant qu'ils sont encore prélevés. */
    private function toCancel(Collection $advice): void
    {
        $keys = $this->memory->get('cancel');
        $found = $keys === [] ? collect() : $this->subscriptions->suggestions()->filter(fn ($s) => in_array($s['key'], $keys, true))
            ->map(fn ($s) => ['id' => substr(md5($s['key']), 0, 8), 'label' => $s['label'], 'yearly' => -$s['monthly'] * 12, 'next' => $s['next_on'], 'fixed' => false]);
        $fixed = MoneyRecurring::query()->whereKey($this->memory->get('cancel_fixed'))->where('active', true)->get()
            ->map(fn (MoneyRecurring $r) => ['id' => 'f'.$r->id, 'label' => $r->label, 'yearly' => -$r->monthlyAmount() * 12, 'next' => $r->next_on, 'fixed' => true]);
        foreach ($found->concat($fixed) as $s) {
            $this->add($advice, 'cancel_'.$s['id'], 'warning', 'Arrêtez « '.e($s['label']).' » : '.$this->m($s['yearly']).' par an',
                'Vous m\'avez dit ne plus vous en servir vraiment.'.($s['next'] instanceof Carbon ? ' Prochain prélèvement vers le '.$s['next']->format('d/m').'.' : ''),
                'Un abonnement oublié se paie toute l\'année.',
                $s['fixed'] ? 'Résiliez-le sur le site du service, puis supprimez-le de vos Fixes.' : 'Résiliez-le sur le site du service : ce conseil disparaît quand il n\'est plus prélevé.',
                $s['yearly'], $s['fixed'] ? route('recurrings.index') : null, $s['fixed'] ? 'Fixes' : null);
        }
    }

    /** Années avant la retraite, à peu près, d'après la tranche d'âge. */
    private function yearsAhead(): ?int
    {
        return ['u35' => 30, 'u50' => 20, 'o50' => 10][$this->profile->get('age')] ?? null;
    }

    /** L'épargne au « strict minimum » : combien de mois elle tiendrait vraiment. */
    private function onMinimum(array $f): string
    {
        $minimum = (int) $this->profile->get('minimum', 0);

        return $minimum > 0 && $minimum < $f['spend'] && $f['liquid'] > 0
            ? ' En vous limitant à votre minimum ('.$this->m($minimum).' par mois), elle tiendrait '.$this->months($f['liquid'] / $minimum).'.' : '';
    }

    /** « Aucun mois creux », dit par la personne : ne pas en deviner. */
    private function saysNoLowMonths(): bool
    {
        return $this->profile->get('low_months') === [];
    }

    /** Projets sans objectif et sans refus : les nommer. */
    private function unplannedProjects(array $projects): array
    {
        $labels = ['vehicle' => 'changer de camion ou de voiture', 'works' => 'des travaux chez vous', 'travel' => 'voyages et loisirs', 'children' => 'les études des enfants', 'home' => 'acheter un logement'];
        $settled = array_filter($this->profile->plans(), fn ($plan) => isset($plan['goal']));

        return array_values(array_diff_key(array_intersect_key($labels, array_flip($projects)), $settled));
    }
}
