<?php

namespace App\Services;

use App\Support\Money;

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
        'risk' => ['Pour placer de l\'argent', null, [
            'prudent' => 'Sécurité d\'abord : je ne veux pas risquer de perdre',
            'balanced' => 'Un peu de risque pour un meilleur rendement',
            'dynamic' => 'J\'accepte des hauts et des bas sur le long terme',
        ], false],
    ];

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

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->answers()[$key] ?? $default;
    }

    /** @param array<string, mixed> $answers */
    public function save(array $answers): void
    {
        $this->settings->set([self::KEY => $answers + ['answered_at' => now()->toIso8601String()]]);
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
     * avec des enfants et un seul revenu.
     */
    public function safetyMonths(): int
    {
        $months = ! $this->independent() && $this->get('income') === 'regular' ? 3 : 6;
        if ((int) $this->get('children', 0) > 0 && $this->get('household') !== 'couple2') {
            $months++;
        }

        return $months;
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

    /** Résumé des réponses, en phrases courtes (« Auto-entrepreneur · rentrées irrégulières… »). */
    public function summary(): array
    {
        $lines = [];
        foreach (['status', 'income', 'pay', 'household', 'housing'] as $key) {
            $value = $this->get($key);
            if ($value !== null && isset(self::QUESTIONS[$key][2][$value])) {
                $lines[] = self::QUESTIONS[$key][2][$value];
            }
        }
        if ($this->lowMonths()) {
            $lines[] = 'Mois creux : '.self::monthList($this->lowMonths());
        }
        if ($this->outsideSavings() > 0) {
            $lines[] = 'Épargne hors de l\'app : '.Money::rounded($this->outsideSavings());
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
