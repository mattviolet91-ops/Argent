<?php

namespace App\Services;

use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * Ce que le conseiller sait de vous : les réponses au questionnaire « Faisons connaissance »
 * (statut, rentrées, mois creux, foyer, protection, projets, rapport au risque). Gardées
 * dans les réglages de l'app, modifiables à tout moment.
 */
class AdvisorProfile
{
    public const KEY = 'advisor.profile';

    public const MONTHS = [1 => 'janvier', 2 => 'février', 3 => 'mars', 4 => 'avril', 5 => 'mai', 6 => 'juin', 7 => 'juillet', 8 => 'août', 9 => 'septembre', 10 => 'octobre', 11 => 'novembre', 12 => 'décembre'];

    /** Questions à choix : clé => [question, aide, choix (valeur => libellé), plusieurs réponses possibles]. */
    public const QUESTIONS = [
        'status' => ['Votre statut', null, [
            'micro' => 'Auto-entrepreneur (micro-entreprise)',
            'ei' => 'Entreprise individuelle au réel',
            'societe' => 'Société (EURL, SARL, SAS…)',
            'salarie' => 'Salarié',
        ], false],
        'activity' => ['Ce que vous facturez', 'Si vous êtes auto-entrepreneur : les seuils de TVA et du régime en dépendent.', [
            'services' => 'La main-d\'œuvre seulement',
            'mixed' => 'Fourniture et pose (je facture aussi les matériaux)',
        ], false],
        'vat' => ['La TVA sur vos factures', null, [
            'franchise' => 'Pas de TVA (franchise en base)',
            'vat' => 'Je facture la TVA',
            'unknown' => 'Je ne sais pas',
        ], false],
        'income' => ['Vos rentrées d\'argent', null, [
            'irregular' => 'Elles montent et descendent selon les chantiers',
            'seasonal' => 'Il y a des mois creux chaque année',
            'regular' => 'À peu près pareilles chaque mois',
        ], false],
        'pay' => ['Comment vous vous payez', null, [
            'fixed' => 'Je me verse le même montant chaque mois',
            'when' => 'Je me verse de l\'argent quand il y en a',
            'same' => 'Perso et pro sont sur le même compte',
        ], false],
        'household' => ['Votre foyer', null, [
            'single' => 'Seul',
            'couple1' => 'En couple, mes rentrées font vivre le foyer',
            'couple2' => 'En couple, avec deux revenus',
        ], false],
        'children' => ['Enfants à charge', null, ['0' => 'Aucun', '1' => '1', '2' => '2', '3' => '3 ou plus'], false],
        'housing' => ['Votre logement', null, [
            'tenant' => 'Locataire',
            'owner_loan' => 'Propriétaire, crédit en cours',
            'owner' => 'Propriétaire, sans crédit',
            'hosted' => 'Logé gratuitement',
        ], false],
        'protection' => ['En cas d\'arrêt de travail (accident, maladie)', 'Une prévoyance verse un revenu si vous ne pouvez plus travailler.', [
            'yes' => 'J\'ai une prévoyance',
            'no' => 'Je n\'ai rien',
            'unknown' => 'Je ne sais pas',
        ], false],
        'retirement' => ['Votre retraite', null, [
            'some' => 'J\'ai commencé (PER, assurance-vie…)',
            'none' => 'Rien de prévu',
        ], false],
        'projects' => ['Vos projets', 'Plusieurs choix possibles.', [
            'home' => 'Acheter un logement',
            'vehicle' => 'Changer de camion ou de voiture',
            'works' => 'Travaux chez moi',
            'business' => 'Développer l\'activité (matériel, embauche)',
            'debts' => 'Rembourser mes dettes',
            'travel' => 'Voyages, loisirs',
            'children' => 'Études des enfants',
            'retirement' => 'Préparer la retraite',
        ], true],
        'priority' => ['Ce qui compte le plus en ce moment', 'Les conseils qui y répondent passent devant.', [
            'month' => 'Finir le mois sans découvert',
            'save' => 'Mettre de l\'argent de côté',
            'project' => 'Réaliser un projet',
            'earn' => 'Gagner plus avec mes chantiers',
            'clear' => 'Y voir plus clair dans mes comptes',
        ], false],
        'partner' => ['Si vos rentrées s\'arrêtaient', 'Pour un couple avec deux revenus : l\'autre revenu suffirait-il pour les dépenses du foyer ?', [
            'yes' => 'Oui, pour l\'essentiel',
            'no' => 'Non, il faut les deux',
        ], false],
        'age' => ['Votre âge', 'Pour savoir combien de temps votre argent peut travailler avant la retraite.', [
            'u35' => 'Moins de 35 ans',
            'u50' => '35 à 49 ans',
            'o50' => '50 ans ou plus',
        ], false],
        'protection_wait' => ['Votre prévoyance paie à partir de…', 'C\'est la « franchise », écrite sur le contrat.', [
            'short' => 'Dans les 2 premières semaines d\'arrêt',
            'month' => 'Environ 1 mois d\'arrêt',
            'long' => '2 mois d\'arrêt ou plus',
            'unknown' => 'Je ne sais pas',
        ], false],
        'decennial' => ['Votre assurance décennale', 'Obligatoire pour les travaux de toiture.', [
            'yes' => 'Oui, à jour',
            'no' => 'Je n\'en ai pas',
            'unknown' => 'Je ne suis pas sûr',
        ], false],
        'workload' => ['Votre carnet de commandes', 'Le travail déjà signé devant vous.', [
            'weeks' => '2 semaines ou moins',
            'month' => 'Environ 1 mois',
            'months' => '2 ou 3 mois',
            'full' => 'Plus de 3 mois',
        ], false],
        'deposit' => ['L\'acompte à la commande', null, [
            'always' => 'J\'en demande toujours un',
            'sometimes' => 'Parfois, sur les gros chantiers',
            'never' => 'Je n\'en demande pas',
        ], false],
        'clients_pay' => ['Vos clients vous paient', null, [
            'fast' => 'À la fin du chantier ou dans la semaine',
            'month' => 'Dans le mois',
            'late' => 'Souvent après plus d\'un mois',
        ], false],
        'prices' => ['Dernière hausse de vos prix', null, [
            'year' => 'Cette année',
            'old' => 'Il y a 1 ou 2 ans',
            'never' => 'Plus de 2 ans, ou jamais',
        ], false],
        'margin' => ['Ce que chaque chantier vous rapporte, frais déduits', null, [
            'yes' => 'Je le sais pour chaque chantier',
            'rough' => 'À peu près',
            'no' => 'Je ne sais pas',
        ], false],
        'contracts' => ['Vos assurances, énergie et téléphone', 'La dernière fois que vous avez comparé les prix.', [
            'year' => 'Cette année',
            'old' => 'Il y a 1 ou 2 ans',
            'never' => 'Plus longtemps, ou jamais',
        ], false],
        'risk' => ['Pour placer de l\'argent', null, [
            'prudent' => 'Sécurité d\'abord : je ne veux pas risquer de perdre',
            'balanced' => 'Un peu de risque pour un meilleur rendement',
            'dynamic' => 'J\'accepte des hauts et des bas sur le long terme',
        ], false],
    ];

    /** Montants : clé => [question, aide, réponse « zéro » (null : il n'y en a pas)]. */
    public const AMOUNTS = [
        'outside' => ['Épargne que vous avez ailleurs', 'Livrets ou comptes que vous ne suivez pas dans l\'app : ils comptent pour votre épargne de précaution.', 'Rien ailleurs'],
        'minimum' => ['Le minimum pour vivre un mois', 'Loyer, courses, assurances, essence… sans les extras.', null],
        'other_credits' => ['Crédits qui ne sont pas dans l\'app', 'Le total des mensualités par mois (logement, voiture, conso).', 'Aucun autre crédit'],
        'big_expense' => ['Grosse dépense prévue dans les 6 mois', 'Outillage, réparation, voyage, travaux… environ combien ?', 'Rien de prévu'],
    ];

    /** Le questionnaire complet, par thème. */
    public const SECTIONS = [
        'Vous et votre foyer' => ['priority', 'household', 'partner', 'children', 'age', 'housing'],
        'Vos rentrées' => ['status', 'income', 'pay', 'activity', 'vat'],
        'Votre argent' => ['minimum', 'outside', 'other_credits', 'big_expense', 'contracts'],
        'Vos chantiers' => ['workload', 'deposit', 'clients_pay', 'prices', 'margin'],
        'Vous protéger' => ['decennial', 'protection', 'protection_wait', 'retirement'],
        'La suite' => ['projects', 'risk'],
    ];

    /** Réponses qui vieillissent : au bout de ce nombre de jours, la question revient. */
    public const EXPIRES = ['workload' => 45, 'big_expense' => 180, 'priority' => 180, 'prices' => 365, 'contracts' => 365];

    /** Questions réservées à un indépendant. */
    private const INDEPENDENT = ['pay', 'workload', 'deposit', 'clients_pay', 'prices', 'margin', 'decennial', 'protection', 'protection_wait'];

    /** Projets qu'un objectif d'épargne peut financer : [nom de l'objectif, icône, question du montant]. */
    public const PLANS = [
        'vehicle' => ['Camion ou voiture', 'voiture', 'Changer de camion ou de voiture : quel budget ?'],
        'home' => ['Apport logement', 'maison', 'Acheter un logement : quel apport visez-vous ?'],
        'works' => ['Travaux à la maison', 'maison', 'Vos travaux chez vous : quel budget ?'],
        'travel' => ['Voyages, loisirs', 'voyage', 'Vos voyages ou loisirs : quel budget ?'],
        'children' => ['Études des enfants', 'famille', 'Les études des enfants : combien voulez-vous mettre de côté ?'],
    ];

    /** Réponse enregistrée sans être une question : dates des réponses et projets chiffrés. */
    private const KEPT = ['dates', 'plans'];

    public function __construct(private readonly Settings $settings) {}

    /** @return array<string, mixed> */
    public function answers(): array
    {
        return (array) $this->settings->get(self::KEY, []);
    }

    public function answered(): bool
    {
        return ! empty($this->answers()['answered_at']);
    }

    /** La réponse, ou $default si la question n'a pas de réponse (ou plus : voir EXPIRES). */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->expired($key) ? $default : ($this->answers()[$key] ?? $default);
    }

    /** @param array<string, mixed> $answers toutes les réponses (remplace les précédentes) */
    public function save(array $answers): void
    {
        $before = $this->answers();
        $dates = (array) ($before['dates'] ?? []);
        foreach (array_keys(self::EXPIRES) as $key) {
            if (! isset($answers[$key])) {
                unset($dates[$key]);
            } elseif (! isset($dates[$key]) || $this->expired($key) || $answers[$key] !== ($before[$key] ?? null)) {
                $dates[$key] = today()->toDateString();
            }
        }
        $this->settings->set([self::KEY => ['dates' => $dates] + $answers + ['answered_at' => now()->toIso8601String()]]);
    }

    /** Une seule réponse, les autres ne changent pas. */
    public function set(string $key, mixed $value): void
    {
        $this->save([$key => $value] + $this->answers());
    }

    /**
     * Questionnaire complet : les questions affichées sont remplacées (vides : sans réponse),
     * celles qui n'étaient pas affichées gardent leur réponse.
     *
     * @param  array<string, mixed>  $answers
     */
    public function saveForm(array $answers): void
    {
        $kept = array_filter($this->answers(), fn ($key) => in_array($key, self::KEPT, true)
            || ($this->known($key) && ! $this->applies($key, false)), ARRAY_FILTER_USE_KEY);
        $this->save($answers + $kept);
    }

    /** Date de la réponse, pour celles qui vieillissent. */
    public function answeredOn(string $key): ?Carbon
    {
        $date = $this->answers()['dates'][$key] ?? null;

        return $date ? Carbon::parse($date) : null;
    }

    private function expired(string $key): bool
    {
        return isset(self::EXPIRES[$key]) && ($this->answeredOn($key)?->lt(today()->subDays(self::EXPIRES[$key])) ?? false);
    }

    private function known(string $key): bool
    {
        return $key === 'low_months' || isset(self::QUESTIONS[$key]) || isset(self::AMOUNTS[$key]);
    }

    /**
     * La question concerne-t-elle cette personne ? $strict : seulement si ses réponses
     * précédentes le disent ; sinon, aussi quand on ne sait pas encore.
     */
    public function applies(string $key, bool $strict = true): bool
    {
        $is = fn (string $parent, array $values) => in_array($this->get($parent), $values, true) || (! $strict && $this->get($parent) === null);

        return match (true) {
            in_array($key, self::INDEPENDENT, true) && ! $this->independent() => false,
            in_array($key, ['activity', 'vat'], true) => $is('status', ['micro']),
            $key === 'partner' => $is('household', ['couple2']),
            $key === 'protection_wait' => $is('protection', ['yes']),
            $key === 'low_months' => $is('income', ['irregular', 'seasonal']),
            default => true,
        };
    }

    /** Part des questions qui ont une réponse, en %. */
    public function progress(): int
    {
        $keys = array_filter([...array_merge(...array_values(self::SECTIONS)), 'low_months'], fn ($key) => $this->applies($key));

        return (int) round(count(array_filter($keys, fn ($key) => $this->get($key) !== null)) * 100 / count($keys));
    }

    /** Projets chiffrés : projet => [amount, months, at, goal]. */
    public function plans(): array
    {
        return array_intersect_key((array) $this->get('plans', []), self::PLANS, array_flip((array) $this->get('projects', [])));
    }

    /** Indépendant (auto-entrepreneur, réel, société), ou pas encore répondu (l'app est faite pour un artisan). */
    public function independent(): bool
    {
        return $this->get('status') !== 'salarie';
    }

    public function micro(): bool
    {
        return $this->get('status') === 'micro';
    }

    /**
     * Épargne de précaution conseillée, en mois de dépenses : 6 pour un indépendant ou des
     * rentrées irrégulières, 3 pour un salarié aux rentrées régulières ; un mois de plus
     * avec des enfants et un seul revenu ; 4 si l'autre revenu du foyer couvre l'essentiel.
     */
    public function safetyMonths(): int
    {
        $months = ! $this->independent() && $this->get('income') === 'regular' ? 3 : 6;
        if ($this->partnerCovers()) {
            return min($months, 4);
        }
        if ((int) $this->get('children', 0) > 0 && $this->get('household') !== 'couple2') {
            $months++;
        }

        return $months;
    }

    /** L'autre revenu du foyer suffit pour l'essentiel. */
    public function partnerCovers(): bool
    {
        return $this->applies('partner') && $this->get('partner') === 'yes';
    }

    /** Trésorerie pro conseillée, en mois de dépenses pro : 3 quand les clients paient tard. */
    public function cushionMonths(): int
    {
        return $this->get('clients_pay') === 'late' ? 3 : MoneyAdvisorService::PRO_CUSHION_MONTHS;
    }

    /** Épargne gardée ailleurs (pas suivie dans l'app), en centimes. */
    public function outsideSavings(): int
    {
        return max(0, (int) $this->get('outside', 0));
    }

    /** @return list<int> mois creux (1 à 12) */
    public function lowMonths(): array
    {
        return array_values(array_map('intval', (array) $this->get('low_months', [])));
    }

    /**
     * Résumé des réponses, en phrases courtes (« Auto-entrepreneur · rentrées irrégulières… ») :
     * du HTML échappé, montants floutés en mode discret.
     *
     * @return list<string>
     */
    public function summary(): array
    {
        $lines = [];
        $prefix = ['priority' => 'Priorité : ', 'workload' => 'Carnet de commandes : '];
        foreach (['priority', 'status', 'income', 'pay', 'household', 'housing', 'workload'] as $key) {
            $value = $this->get($key);
            if ($value !== null && isset(self::QUESTIONS[$key][2][$value])) {
                $label = self::QUESTIONS[$key][2][$value];
                $lines[] = e(($prefix[$key] ?? '').(isset($prefix[$key]) ? lcfirst($label) : $label));
            }
        }
        if ($this->lowMonths()) {
            $lines[] = 'Mois creux : '.self::monthList($this->lowMonths());
        }
        foreach (['minimum' => 'Minimum pour vivre', 'outside' => 'Épargne hors de l\'app', 'other_credits' => 'Autres crédits, par mois', 'big_expense' => 'Grosse dépense à venir'] as $key => $label) {
            if ((int) $this->get($key, 0) > 0) {
                $lines[] = e($label).' : <span class="m-amt">'.e(Money::rounded((int) $this->get($key))).'</span>';
            }
        }

        return $lines;
    }

    /** [1, 2] → « janvier et février ». */
    public static function monthList(array $months): string
    {
        $names = array_map(fn ($m) => self::MONTHS[(int) $m] ?? '', $months);
        $last = array_pop($names);

        return $names ? implode(', ', $names).' et '.$last : (string) $last;
    }
}
