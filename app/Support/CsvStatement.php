<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Lecture d'un export CSV de banque, quelle que soit la banque : séparateur, encodage,
 * lignes d'avant le tableau, libellés sur plusieurs lignes… Les colonnes sont reconnues
 * à leur titre (français ou anglais) et, sinon, à leur contenu (dates, montants, textes).
 */
final class CsvStatement
{
    private const DELIMITERS = [';', "\t", ',', '|'];

    /** Colonnes de chiffres qui ne sont pas le montant de l'opération. */
    private const NOT_AMOUNT = '/\b(solde|balance|iban|bic|compte|account|numero|num|reference|ref|code|rib|taux|rate|frais|fee|fees|commission|francs?|original|origine|initial|ht|tva|vat|cheque|id|mcc)\b/';

    /** Mots de titres montrés tels quels dans les détails techniques (tout le reste est masqué). */
    private const TITLES = 'dates?|valeur|value|op[ée]rations?|libell[ée]s?|descriptions?|montants?|amount|d[ée]bits?|cr[ée]dits?|soldes?|balance|euros?|eur|type|nature|d[ée]tails?|r[ée]f[ée]rences?|cat[ée]gories?|devise|currency|sens|tiers|b[ée]n[ée]ficiaire|entr[ée]es?|sorties?|retraits?|d[ée]p[oô]ts?|[ée]tat|statut|state|status|comptabilisation|compta|transaction|booking|started|completed|commentaire|label|name|nom|ancien|nouveau|total|page|relev[ée]|compte';

    /**
     * Ce qui a été vu, sans les données (dépannage).
     *
     * @var array{delimiter?: string, columns?: string, shapes?: list<string>}
     */
    public array $report = [];

    /** @return list<array{date: string, label: string, amount: int, fitid: null, guessed?: bool}> */
    public function read(string $content): array
    {
        $content = preg_replace('/^\s*sep=.\R/i', '', $content) ?? $content;
        $best = [];
        $tables = [];
        foreach (self::DELIMITERS as $delimiter) {
            if (! str_contains($content, $delimiter)) {
                continue;
            }
            // Guillemets respectés (libellé sur plusieurs lignes), puis ligne à ligne, lignes entières entre guillemets, et sans tenir compte des guillemets (l'un d'eux oublié).
            foreach (['quoted', 'lines', 'unwrapped', 'split'] as $mode) {
                $table = $this->table($content, $delimiter, $mode);
                $tables[$delimiter] ??= $table;
                [$rows, $columns] = $this->operations($table);
                if (count($rows) > count($best)) {
                    $best = $rows;
                    $this->report = ['delimiter' => $delimiter, 'columns' => $columns];
                }
            }
        }
        if ($best === []) {
            uasort($tables, fn ($a, $b) => array_sum(array_map('count', $b)) <=> array_sum(array_map('count', $a)));
            $this->report = ['delimiter' => (string) (array_key_first($tables) ?? 'aucun'), 'shapes' => $this->shapes(reset($tables) ?: array_map(fn ($l) => [$l], preg_split('/\R/u', $content) ?: []))];
        }

        return $best;
    }

    /** @return list<list<string>> */
    private function table(string $content, string $delimiter, string $mode): array
    {
        $clean = fn (?array $cells) => array_map(function ($cell) {
            $cell = trim((string) $cell, " \t\r\n\0\u{A0}");

            // Excel : ="0123456"
            return preg_match('/^="?([^"]*)"?$/', $cell, $m) ? $m[1] : (string) preg_replace('/\s+/u', ' ', $cell);
        }, $cells ?? []);

        $table = [];
        if ($mode === 'quoted') {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, str_replace(["\r\n", "\r"], "\n", $content));
            rewind($stream);
            while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                $table[] = $clean($cells);
            }
            fclose($stream);

            return $table;
        }
        foreach (preg_split('/\r\n|\r|\n/', trim($content)) ?: [] as $line) {
            if ($mode === 'unwrapped') {
                if (preg_match('/^\s*"(.*)"[;,\s]*$/', $line, $m)) {
                    $line = str_replace('""', '"', $m[1]);
                }
            }
            $table[] = $clean($mode === 'split' ? array_map(fn ($cell) => trim($cell, ' "'), explode($delimiter, $line)) : str_getcsv($line, $delimiter, '"', ''));
        }

        return $table;
    }

    /**
     * @param  list<list<string>>  $table
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function operations(array $table): array
    {
        [$header, $columns] = $this->header($table);
        $body = $header === null ? $table : array_slice($table, $header + 1);
        $columns = $this->complete($columns, $body, $header === null ? [] : $table[$header]);
        if ($columns['date'] === null || ($columns['amount'] === null && $columns['debit'] === null && $columns['credit'] === null)) {
            return [[], ''];
        }
        $cell = fn (array $cells, ?int $i) => $i === null ? '' : ($cells[$i] ?? '');

        // Dates à l'américaine (10/25/2026) : seulement si le fichier le montre.
        $american = false;
        foreach ($body as $cells) {
            if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-]\d{2,4}\b/', $cell($cells, $columns['date']), $m)) {
                if ((int) $m[1] > 12) {
                    $american = false;
                    break;
                }
                $american = $american || (int) $m[2] > 12;
            }
        }

        // Signe des centimes, colonne par colonne (« 9.690 » : 9,69 € si tous les montants ont 3 décimales).
        $column = fn (string $name) => $columns[$name] === null ? [] : array_map(fn ($cells) => $cell($cells, $columns[$name]), $body);
        $marks = ['amount' => self::decimalMark($column('amount')), 'fee' => self::decimalMark($column('fee'))];
        $marks['debit'] = $marks['credit'] = self::decimalMark([...$column('debit'), ...$column('credit')]);

        $rows = [];
        $signed = false;
        foreach ($body as $cells) {
            $date = self::date($cell($cells, $columns['date']), $american);
            if ($date === null || preg_match('/annul|revers|revert|declin|refus|rejet|fail|echou|cancel/i', Str::ascii($cell($cells, $columns['state'])))) {
                continue;
            }
            if ($columns['amount'] !== null) {
                $raw = $cell($cells, $columns['amount']);
                $amount = self::amount($raw, $marks['amount']);
                $signed = $signed || ($amount !== null && ($amount < 0 || str_contains($raw, '+')));
                if ($amount !== null && $columns['sense'] !== null) {
                    $sense = self::sense($cell($cells, $columns['sense']));
                    $amount = $sense === null ? $amount : $sense * abs($amount);
                    $signed = true;
                }
                // Frais comptés à part (Revolut) : ils sortent aussi du compte.
                if ($amount !== null && $columns['fee'] !== null && $columns['state'] !== null) {
                    $amount -= abs((int) self::amount($cell($cells, $columns['fee']), $marks['fee'] ?? $marks['amount']));
                }
            } else {
                $amount = abs((int) self::amount($cell($cells, $columns['credit']), $marks['credit'])) - abs((int) self::amount($cell($cells, $columns['debit']), $marks['debit']));
                $signed = true;
            }
            if (! $amount) {
                continue;
            }
            $label = Str::squish(collect($columns['labels'])->map(fn ($i) => $cells[$i] ?? '')->filter()->unique()->implode(' · '));
            $label = self::withoutAmount($label, $amount);
            // Ligne de solde, pas une opération.
            if (preg_match('/^(ancien |nouveau )?solde\b/i', $label)) {
                continue;
            }
            $rows[] = ['date' => $date, 'label' => mb_substr($label !== '' ? $label : 'Opération', 0, 160), 'amount' => $amount, 'fitid' => null];
        }
        // Export sans titres (LCL, BNP) : première ou dernière ligne = solde du compte, sans vrai libellé.
        if ($header === null && count($rows) > 1) {
            $named = fn (array $row) => (bool) preg_match('/\p{L}{3}/u', $row['label']) && $row['label'] !== 'Opération';
            if (! $named(end($rows)) && $named($rows[0])) {
                array_pop($rows);
            } elseif (! $named($rows[0]) && $named(end($rows))) {
                array_shift($rows);
            }
        }
        // Aucun signe nulle part : le sens est deviné, et peut être inversé dans l'aperçu.
        if (! $signed && count($rows) >= 4) {
            $rows = array_map(fn ($row) => ['guessed' => true, 'amount' => abs($row['amount']) * StatementWords::sign($row['label'])] + $row, $rows);
        }

        return [$rows, implode(' ', array_map(fn ($k, $v) => $k.'='.(is_array($v) ? implode('+', $v) : ($v ?? '-')), array_keys($columns), $columns))];
    }

    /**
     * Ligne de titres : la première qui nomme une date et un montant ; sinon celle qui en nomme le plus.
     *
     * @param  list<list<string>>  $table
     * @return array{0: ?int, 1: array{date: ?int, amount: ?int, debit: ?int, credit: ?int, sense: ?int, fee: ?int, state: ?int, labels: list<int>}}
     */
    private function header(array $table): array
    {
        $partial = null;
        foreach (array_slice($table, 0, 80, true) as $index => $cells) {
            if (count($cells) < 2) {
                continue;
            }
            $columns = $this->columns($cells);
            $money = $columns['amount'] ?? $columns['debit'] ?? $columns['credit'];
            // Une ligne « Date ;30/12/2026 » d'avant le tableau n'est pas une ligne de titres.
            if ($columns['date'] === null || array_filter($cells, fn ($c) => self::date($c) !== null) !== []) {
                continue;
            }
            if ($money !== null) {
                return [$index, $columns];
            }
            if ($partial === null && $columns['labels'] !== []) {
                $partial = [$index, $columns];
            }
        }

        return $partial ?? [null, $this->columns([])];
    }

    /**
     * Colonnes d'après leur titre.
     *
     * @param  list<string>  $cells
     * @return array{date: ?int, amount: ?int, debit: ?int, credit: ?int, sense: ?int, fee: ?int, state: ?int, labels: list<int>}
     */
    private function columns(array $cells): array
    {
        $found = ['date' => null, 'amount' => null, 'debit' => null, 'credit' => null, 'sense' => null, 'fee' => null, 'state' => null, 'labels' => []];
        $dateScore = $amountScore = 0;
        $others = [];
        foreach ($cells as $i => $cell) {
            $name = self::title($cell);
            if ($name === '') {
                continue;
            }
            if (preg_match('/^date|\bdate$|^jour$|^completed on$/', $name)) {
                // Date d'opération plutôt que date de valeur.
                $score = match (true) {
                    (bool) preg_match('/valeur|value|\bval\b/', $name) => 1,
                    $name === 'date' || preg_match('/operation|\bop\b|booking|started|debut/', $name) => 3,
                    default => 2,
                };
                if ($score > $dateScore) {
                    [$found['date'], $dateScore] = [$i, $score];
                }
            } elseif (preg_match('/^(sens|debit credit|credit debit|d c|dc|type debit credit)$/', $name)) {
                $found['sense'] ??= $i;
            } elseif (preg_match('/^(frais|fee)$/', $name)) {
                $found['fee'] ??= $i;
            } elseif (preg_match('/^(etat|state|status|statut)$/', $name)) {
                $found['state'] ??= $i;
            } elseif (preg_match('/^debit|\bdebits?$|\b(sortant|sortie|sorties|retrait|retraits|depense|depenses|withdrawals?|paid out|money out)\b/', $name) && ! preg_match(self::NOT_AMOUNT, $name)) {
                $found['debit'] ??= $i;
            } elseif (preg_match('/^credit|\bcredits?$|\b(entrant|entree|entrees|depot|depots|recette|recettes|deposits?|paid in|money in)\b/', $name) && ! preg_match(self::NOT_AMOUNT, $name)) {
                $found['credit'] ??= $i;
            } elseif (preg_match('/\b(montant|amount|somme|net)\b/', $name) && ! preg_match(self::NOT_AMOUNT, $name)) {
                $score = preg_match('/^(montant|amount)|^somme$|^net$/', $name) ? 2 : 1;
                if ($score > $amountScore) {
                    [$found['amount'], $amountScore] = [$i, $score];
                }
            } elseif (preg_match('/^(libelle|description|intitule|detail|nature|operation|commentaire|beneficiaire|tiers|memo)/', $name)) {
                $found['labels'][] = $i;
            } elseif (preg_match('/^(label|nom|name|motif|objet|communication|marchand|merchant|commercant|payee|counterparty|contrepartie|payment reference|reference de paiement)\b|\b(partner|counterparty|merchant) name\b|\blibelle\b/', $name)) {
                $others[] = $i;
            }
        }
        $found['labels'] = $found['labels'] ?: $others;
        // Un seul des deux (« Débit » sans « Crédit ») et un montant : le montant suffit.
        if ($found['amount'] !== null && ($found['debit'] === null || $found['credit'] === null)) {
            $found['debit'] = $found['credit'] = null;
        } elseif ($found['debit'] !== null && $found['credit'] !== null) {
            $found['amount'] = null;
        }

        return $found;
    }

    /**
     * Colonnes manquantes, d'après le contenu des lignes.
     *
     * @param  array<string, mixed>  $columns
     * @param  list<list<string>>  $body
     * @param  list<string>  $titles
     * @return array<string, mixed>
     */
    private function complete(array $columns, array $body, array $titles): array
    {
        $body = array_slice($body, 0, 400);
        $width = $body === [] ? 0 : max(array_map('count', $body));
        $count = fn (int $i, callable $test, array $rows) => count(array_filter($rows, fn ($cells) => ($cells[$i] ?? '') !== '' && $test($cells[$i])));

        $isDate = fn ($v) => (self::date($v) ?? self::date($v, true)) !== null;
        if ($columns['date'] === null || $count($columns['date'], $isDate, $body) === 0) {
            $columns['date'] = null;
            $most = 0;
            for ($i = 0; $i < $width; $i++) {
                if (($n = $count($i, $isDate, $body)) > $most) {
                    [$columns['date'], $most] = [$i, $n];
                }
            }
        }
        if ($columns['date'] === null) {
            return $columns;
        }
        $dated = array_values(array_filter($body, fn ($cells) => $isDate($cells[$columns['date']] ?? '')));

        $isAmount = fn ($v) => self::amount($v) !== null;
        $known = array_filter([$columns['amount'], $columns['debit'], $columns['credit']], fn ($i) => $i !== null);
        if ($known === [] || array_sum(array_map(fn ($i) => $count($i, $isAmount, $dated), $known)) === 0) {
            $columns['amount'] = $columns['debit'] = $columns['credit'] = null;
            $candidates = [];
            for ($i = 0; $i < $width; $i++) {
                $filled = $count($i, fn () => true, $dated);
                if ($i === $columns['date'] || $filled === 0 || preg_match(self::NOT_AMOUNT, self::title($titles[$i] ?? ''))) {
                    continue;
                }
                // Des montants : des centimes ou un signe quelque part (pas un numéro ni un code).
                if ($count($i, $isAmount, $dated) >= 0.9 * $filled && $count($i, fn ($v) => $isAmount($v) && preg_match('/[.,]\d{1,2}\D*$|^\s*[+\-−]/u', $v), $dated) > 0) {
                    $candidates[] = $i;
                }
            }
            $columns = array_merge($columns, $this->pickAmounts($candidates, $dated));
        }

        // Débit ou crédit écrit dans une colonne à part.
        if ($columns['amount'] !== null && $columns['sense'] === null && $count($columns['amount'], fn ($v) => (int) self::amount($v) < 0, $dated) === 0) {
            for ($i = 0; $i < $width; $i++) {
                if ($dated !== [] && $count($i, fn ($v) => self::sense($v) !== null, $dated) === count($dated)) {
                    $columns['sense'] = $i;
                    break;
                }
            }
        }

        // Libellé : la colonne de texte la plus parlante.
        if ($columns['labels'] === [] || array_sum(array_map(fn ($i) => $count($i, fn () => true, $dated), $columns['labels'])) === 0) {
            $scores = [];
            for ($i = 0; $i < $width; $i++) {
                if (in_array($i, [$columns['date'], $columns['amount'], $columns['debit'], $columns['credit'], $columns['sense'], $columns['state']], true)) {
                    continue;
                }
                $texts = array_filter(array_map(fn ($cells) => $cells[$i] ?? '', $dated), fn ($v) => preg_match('/\p{L}{3}/u', $v) && ! $isDate($v) && ! $isAmount($v));
                if ($texts !== []) {
                    $scores[$i] = array_sum(array_map('mb_strlen', $texts)) / count($dated) * (0.3 + count(array_unique($texts)) / count($dated));
                }
            }
            arsort($scores);
            $columns['labels'] = array_slice(array_keys($scores), 0, 1);
        }

        return $columns;
    }

    /**
     * Parmi les colonnes de montants : débit et crédit (jamais remplies ensemble), ou le
     * montant et le solde (celui qui varie du montant d'une ligne à l'autre).
     *
     * @param  list<int>  $candidates
     * @param  list<list<string>>  $rows
     * @return array{amount: ?int, debit: ?int, credit: ?int}
     */
    private function pickAmounts(array $candidates, array $rows): array
    {
        $none = ['amount' => null, 'debit' => null, 'credit' => null];
        $marks = [];
        foreach ($candidates as $i) {
            $marks[$i] = self::decimalMark(array_map(fn ($cells) => $cells[$i] ?? '', $rows));
        }
        $value = fn (array $cells, int $i) => (int) self::amount($cells[$i] ?? '', $marks[$i]);
        foreach ($candidates as $k => $a) {
            foreach (array_slice($candidates, $k + 1) as $b) {
                $either = array_filter($rows, fn ($cells) => ($value($cells, $a) !== 0) !== ($value($cells, $b) !== 0));
                if ($either !== [] && count($either) === count($rows) && array_filter($rows, fn ($cells) => $value($cells, $a) !== 0) !== [] && array_filter($rows, fn ($cells) => $value($cells, $b) !== 0) !== []) {
                    // Les sorties à gauche, sauf si seule la colonne de droite a des montants négatifs.
                    $negative = fn (int $i) => array_filter($rows, fn ($cells) => $value($cells, $i) < 0) !== [];

                    return $negative($b) && ! $negative($a) ? ['debit' => $b, 'credit' => $a] + $none : ['debit' => $a, 'credit' => $b] + $none;
                }
            }
        }
        // Le solde varie du montant : ce n'est pas lui.
        foreach ($candidates as $balance) {
            foreach ($candidates as $amount) {
                if ($amount === $balance || count($rows) < 2) {
                    continue;
                }
                for ($i = 1, $up = $down = 0; $i < count($rows); $i++) {
                    $move = $value($rows[$i], $balance) - $value($rows[$i - 1], $balance);
                    $up += (int) (abs($move) === abs($value($rows[$i], $amount)));
                    $down += (int) (abs($move) === abs($value($rows[$i - 1], $amount)));
                }
                if (max($up, $down) >= 0.8 * (count($rows) - 1)) {
                    return ['amount' => $amount] + $none;
                }
            }
        }
        // Sinon, la colonne qui contient des montants négatifs ; à défaut la première.
        foreach ($candidates as $i) {
            if (array_filter($rows, fn ($cells) => $value($cells, $i) < 0) !== []) {
                return ['amount' => $i] + $none;
            }
        }

        return ['amount' => $candidates[0] ?? null] + $none;
    }

    /** « dateOp », « montant_operation », « Date de l'opération (UTC) » → mots simples. */
    private static function title(string $cell): string
    {
        $cell = preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', $cell) ?? $cell;

        return Str::of($cell)->ascii()->lower()->replaceMatches('/[^a-z ]/', ' ')->squish()->value();
    }

    /** Colonne « Sens » : débit (−1) ou crédit (1). */
    private static function sense(string $value): ?int
    {
        return match (Str::of($value)->ascii()->lower()->trim()->value()) {
            'd', 'debit', 'db', 'dbit', '-', 'sortie', 'depense', 'out' => -1,
            'c', 'credit', 'cr', 'crdt', '+', 'entree', 'recette', 'in' => 1,
            default => null,
        };
    }

    /** Montant répété au bout du libellé (« AUCHAN, -9.69 EUR ») : retiré. */
    public static function withoutAmount(string $label, int $amount): string
    {
        return preg_match('/^(.*\p{L}.*?)[\s,;·\-]+([+\-−]?\s?\d{1,3}(?:[ .,]?\d{3})*[.,]\d{2})\s?(?:EUR|€)$/u', $label, $m) && abs((int) self::amount($m[2])) === abs($amount)
            ? trim($m[1]) : $label;
    }

    /** Date d'une cellule, avec ou sans heure : 05/10/2026, 2026-10-05T12:00Z, 5 oct. 2026, Oct 5, 2026… */
    public static function date(string $value, bool $american = false): ?string
    {
        $value = trim(preg_replace('/^(lun|mar|mer|jeu|ven|sam|dim)[a-z]*\.?,?\s+(?=\d)/iu', '', trim($value)) ?? '');
        $time = '(?:(?:[T\s,]|\s+à\s+)\s*\d{1,2}[:h]\d{2}.*)?$/iu';
        if (preg_match('/^(\d{4})[\-\/.](\d{1,2})[\-\/.](\d{1,2})'.$time, $value, $m) || preg_match('/^(20\d{2})(\d{2})(\d{2})$/', $value, $m)) {
            [$year, $month, $day] = [$m[1], $m[2], $m[3]];
        } elseif (preg_match('/^(\d{1,2})[\-\/. ](\d{1,2})[\-\/. ](\d{4}|\d{2})'.$time, $value, $m)) {
            [$year, $month, $day] = $american ? [$m[3], $m[1], $m[2]] : [$m[3], $m[2], $m[1]];
        } elseif (preg_match('/^(\d{1,2})(?:er)?[\s\-]+(\p{L}{3,9})\.?,?[\s\-]+(\d{4}|\d{2})'.$time, $value, $m)) {
            [$year, $month, $day] = [$m[3], StatementWords::month($m[2]), $m[1]];
        } elseif (preg_match('/^(\p{L}{3,9})\.?\s+(\d{1,2}),?\s+(\d{4})'.$time, $value, $m)) {
            [$year, $month, $day] = [$m[3], StatementWords::month($m[1]), $m[2]];
        } else {
            return null;
        }
        $year = (int) $year < 100 ? (int) $year + 2000 : (int) $year;

        return $year >= 1990 && $year <= (int) date('Y') + 2 && checkdate((int) $month, (int) $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * Le signe des centimes dans une colonne : « , » ou « . ». Sert aux montants à 3 décimales
     * (« 9.690 »), qui ressemblent à des milliers. null : la colonne ne le dit pas.
     *
     * @param  list<string>  $cells
     */
    public static function decimalMark(array $cells): ?string
    {
        $filled = 0;
        $three = [',' => 0, '.' => 0];
        $proof = null;
        foreach ($cells as $cell) {
            if (self::amount($cell) === null || ! preg_match('/\d[\d.,\s\x{00A0}\x{202F}\'’]*/u', $cell, $m)) {
                continue;
            }
            $number = rtrim($m[0], " .,'’\u{A0}\u{202F}");
            $filled++;
            if (! preg_match('/([.,])(\d+)$/', $number, $end)) {
                continue;
            }
            $other = $end[1] === ',' ? '.' : ',';
            $once = substr_count($number, $end[1]) === 1;
            // « 1,234.560 », « 45.20 », « 0.500 », « 1234.560 » : sans doute possible.
            if ($once && (str_contains($number, $other) || strlen($end[2]) !== 3 || preg_match('/^(0|\d{4,})[.,]/', $number))) {
                $proof ??= $end[1];
            }
            $three[$end[1]] += $once && strlen($end[2]) === 3 ? 1 : 0;
        }
        if ($proof !== null) {
            return $proof;
        }
        // Tous écrits avec 3 chiffres après le signe : des décimales, pas que des milliers ronds.
        foreach ($three as $mark => $count) {
            if ($count >= 2 && $count === $filled) {
                return $mark;
            }
        }

        return null;
    }

    /**
     * « -1 234,56 », « 1.234,56 », « €1,200.00 », « (45,20) », « 45,20- » → centimes.
     * $mark : le signe des centimes, s'il est connu (decimalMark).
     */
    public static function amount(string $value, ?string $mark = null): ?int
    {
        $value = str_replace(['−', '–', '﹣'], '-', $value);
        $value = preg_replace('/(EUR(OS?)?|€|¤|[\s\x{00A0}\x{202F}\x{2009}\'’])/iu', '', $value) ?? '';
        if (preg_match('/^\((.+)\)$/', $value, $m) || preg_match('/^([^\-+]+)-$/', $value, $m)) {
            $value = '-'.$m[1];
        }
        if (! preg_match('/^([+\-]?)(\d[\d.,]*|[.,]\d+)\+?$/', $value, $m)) {
            return null;
        }
        [$sign, $number] = [$m[1], $m[2]];
        // Le dernier séparateur est celui des centimes, sauf « 1.200 » ou « 1,200,000 » (milliers).
        $cut = max((int) strrpos($number, ','), (int) strrpos($number, '.'));
        $thousands = (bool) preg_match('/^\d{1,3}(?:([.,])\d{3})(?:\1\d{3})*$/', $number);
        if (! preg_match('/[.,]/', $number) || ($thousands && ($mark === null || substr_count($number, $mark) !== 1))) {
            [$units, $decimals] = [preg_replace('/\D/', '', $number), ''];
        } else {
            [$units, $decimals] = [preg_replace('/\D/', '', substr($number, 0, $cut)), substr($number, $cut + 1)];
        }
        if (strlen((string) $units) > 9 || ! ctype_digit($decimals === '' ? '0' : $decimals)) {
            return null;
        }
        $cents = (int) $units * 100 + (int) round((float) ('0.'.($decimals === '' ? '0' : $decimals)) * 100);

        return $sign === '-' ? -$cents : $cents;
    }

    /** Allure d'une ligne sans ses données : lettres → « a », chiffres → « 9 », titres de colonnes gardés. */
    public static function mask(string $text): string
    {
        $parts = preg_split('/(?<!\p{L})('.self::TITLES.')(?!\p{L})/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $part) {
            $parts[$i] = $i % 2 ? $part : preg_replace(['/\p{L}/u', '/\d/'], ['a', '9'], $part);
        }

        return mb_substr(implode('', $parts), 0, 140);
    }

    /**
     * @param  list<list<string>>  $table
     * @return list<string>
     */
    private function shapes(array $table): array
    {
        $lines = array_values(array_filter(array_map(fn ($cells) => trim(self::mask(implode(' | ', array_slice($cells, 0, 14)))), $table), fn ($l) => trim($l, ' |') !== ''));

        return array_slice($lines, 0, 14);
    }
}
