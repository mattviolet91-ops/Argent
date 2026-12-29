<?php

namespace App\Services;

use Illuminate\Support\Carbon;

/**
 * Ce que le conseiller retient d'une visite à l'autre : opérations exceptionnelles (mises à
 * part des moyennes) ou habituelles, faux virements, questions passées, conseils suivis ou
 * remis à plus tard, et la note de chaque mois.
 */
class AdvisorMemory
{
    private const KEY = 'advisor.memory';

    /** Au-delà, les plus anciens identifiants sont oubliés. */
    private const MAX = 400;

    /** Un conseil remis à plus tard ou fait revient après ce délai s'il est toujours d'actualité. */
    public const SNOOZE_DAYS = 30;

    /** Une urgence ne se met de côté qu'une semaine. */
    public const SNOOZE_DAYS_URGENT = 7;

    public function __construct(private readonly Settings $settings) {}

    /** @return array<int|string, mixed> */
    public function get(string $list): array
    {
        return (array) (((array) $this->settings->get(self::KEY, []))[$list] ?? []);
    }

    /** @param array<int|string, mixed> $value */
    public function put(string $list, array $value): void
    {
        $this->settings->set([self::KEY => [$list => $value] + (array) $this->settings->get(self::KEY, [])]);
    }

    /** @param list<int|string> $values */
    public function add(string $list, array $values): void
    {
        $this->put($list, array_slice(array_values(array_unique([...$this->get($list), ...$values])), -self::MAX));
    }

    public function remove(string $list, int|string $value): void
    {
        $this->put($list, array_values(array_filter($this->get($list), fn ($v) => $v != $value)));
    }

    // ---- Questions passées ----

    public function skip(string $question): void
    {
        $this->put('skipped', [$question => today()->addDays(self::SNOOZE_DAYS)->toDateString()] + $this->get('skipped'));
    }

    public function skipped(string $question): bool
    {
        return ($this->get('skipped')[$question] ?? '') > today()->toDateString();
    }

    // ---- Suivi des conseils ----

    /** « Fait » (done) ou « Plus tard » (later). */
    public function follow(string $advice, string $state, bool $urgent): void
    {
        $days = $urgent ? self::SNOOZE_DAYS_URGENT : self::SNOOZE_DAYS;
        $this->put('follow', [$advice => ['state' => $state, 'at' => today()->toDateString(), 'until' => today()->addDays($days)->toDateString()]] + $this->get('follow'));
    }

    public function unfollow(string $advice): void
    {
        $this->put('follow', array_diff_key($this->get('follow'), [$advice => true]));
    }

    /** @return array{state: string, at: Carbon, hidden: bool}|null */
    public function followed(string $advice): ?array
    {
        $entry = $this->get('follow')[$advice] ?? null;

        return is_array($entry) ? ['state' => $entry['state'], 'at' => Carbon::parse($entry['at']), 'hidden' => $entry['until'] > today()->toDateString()] : null;
    }

    // ---- Note de chaque mois ----

    public function rememberScore(int $score): void
    {
        $history = $this->get('scores');
        $month = today()->format('Y-m');
        if (($history[$month] ?? null) !== $score) {
            $history[$month] = $score;
            ksort($history);
            $this->put('scores', array_slice($history, -12, null, true));
        }
    }

    /** @return array<string, int> mois (Y-m) => note, du plus ancien au plus récent */
    public function scores(): array
    {
        return array_map('intval', $this->get('scores'));
    }
}
