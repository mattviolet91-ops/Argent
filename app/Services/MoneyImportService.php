<?php

namespace App\Services;

use App\Models\MoneyAccount;
use App\Models\MoneyCategory;
use App\Models\MoneyRecurring;
use App\Models\MoneyRule;
use App\Models\MoneyScopeRule;
use App\Models\MoneyTransaction;
use App\Support\CsvStatement;
use App\Support\Money;
use App\Support\PdfDecryptor;
use App\Support\StatementWords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Smalot\PdfParser\Config as PdfConfig;
use Smalot\PdfParser\Header as PdfHeader;
use Smalot\PdfParser\Page as PdfPage;
use Smalot\PdfParser\Parser as PdfParser;
use Smalot\PdfParser\PDFObject;
use Smalot\PdfParser\XObject\Form as PdfForm;

/**
 * Import d'un relevé bancaire : fichier CSV (export Excel de la banque) ou OFX.
 * Les colonnes sont reconnues toutes seules (date, libellé, montant ou débit/crédit),
 * les lignes déjà importées sont écartées, celles qui ressemblent à un mouvement
 * déjà saisi (paiement d'un devis, dépense fixe…) sont décochées, et la catégorie
 * est devinée grâce aux règles apprises lors des imports précédents.
 */
class MoneyImportService
{
    public const MAX_ROWS = 2000;

    /** Mots des libellés bancaires qui ne disent rien du commerçant. */
    private const NOISE = [
        'prlv', 'sepa', 'prelevement', 'carte', 'cb', 'vir', 'virement', 'recu', 'emis', 'inst', 'instantane', 'paiement', 'achat',
        'facture', 'retrait', 'dab', 'europeen', 'faveur', 'de', 'du', 'des', 'la', 'le', 'les', 'en', 'par', 'pour', 'ref', 'mandat',
        'ech', 'date', 'web', 'avoir', 'remise', 'cheque', 'chq', 'operation', 'sur', 'mr', 'mme', 'm', 'ste', 'sas', 'sarl',
    ];

    /**
     * Lit le fichier (CSV, OFX ou PDF). Retourne les lignes [date Y-m-d, libellé, montant en
     * centimes, identifiant banque] ; « guessed » : sens (entrée ou sortie) deviné, d'un PDF.
     *
     * @return list<array{date: string, label: string, amount: int, fitid: ?string, guessed?: bool}>
     */
    public function parse(string $content, string $password = ''): array
    {
        $this->pdfIssue = $this->pdfCheck = null;
        $this->pdfReport = [];
        // Relevé PDF (celui envoyé par la banque chaque mois) ; quelques octets avant « %PDF » sont tolérés.
        $start = strpos(substr($content, 0, 1024), '%PDF-');
        if ($start !== false) {
            return array_slice($this->parsePdf(substr($content, $start), $password), 0, self::MAX_ROWS);
        }
        $content = $this->toUtf8($content);

        $rows = (str_contains($content, '<STMTTRN>') || str_contains(strtoupper(substr($content, 0, 400)), 'OFXHEADER'))
            ? $this->parseOfx($content)
            : $this->parseCsv($content);

        return array_slice($rows, 0, self::MAX_ROWS);
    }

    /**
     * Prépare l'aperçu : doublons, ressemblances, catégories et perso / pro proposés.
     * Statut « price » : prélèvement d'une dépense fixe arrivé à un autre prix (abonnement
     * plus cher…) ; il remplace le prélèvement prévu à l'ancien prix.
     *
     * @param  list<array{date: string, label: string, amount: int, fitid: ?string, guessed?: bool}>  $rows
     * @return list<array{date: string, label: string, amount: int, hash: string, status: string, category_id: ?int, similar: ?string, scope: string, scope_hint: string, guessed: bool, replaces?: int, recurring_id?: int, old_amount?: int}>
     */
    public function preview(MoneyAccount $account, array $rows): array
    {
        $hashes = array_map(fn ($row) => $this->hash($account, $row), $rows);
        $known = MoneyTransaction::query()->whereIn('import_hash', $hashes)->pluck('import_hash')->flip();
        $rules = $this->rules();
        $scopeRules = $this->scopeRules();
        $categoryScopes = MoneyCategory::query()->pluck('scope', 'id');

        if ($rows !== []) {
            $dates = array_column($rows, 'date');
            $nearby = MoneyTransaction::query()->where('account_id', $account->id)->where('source', '!=', 'import')
                ->whereDate('occurred_on', '>=', Carbon::parse(min($dates))->subDays(5))
                ->whereDate('occurred_on', '<=', Carbon::parse(max($dates))->addDays(5))
                ->get(['id', 'occurred_on', 'amount', 'label', 'source', 'recurring_id', 'category_id', 'bank_ref']);
        } else {
            $nearby = collect();
        }
        $used = [];
        $recurringKeywords = $this->recurringKeywords($nearby->where('source', 'recurring')->pluck('recurring_id')->filter()->unique()->all());

        $preview = [];
        foreach ($rows as $i => $row) {
            $similar = null;
            $status = isset($known[$hashes[$i]]) ? 'known' : 'new';
            if ($status === 'new') {
                $match = $nearby->first(fn (MoneyTransaction $t) => ! isset($used[$t->id]) && $t->amount === $row['amount']
                    && abs($t->occurred_on->diffInDays(Carbon::parse($row['date']), false)) <= 5);
                if ($match) {
                    $used[$match->id] = true;
                    $status = 'similar';
                    $similar = $match->label.' ('.$match->occurred_on->format('d/m').')';
                }
            }
            $extra = [];
            // Même commerçant qu'une dépense fixe prévue ces jours-là, mais à un autre prix.
            if ($status === 'new' && $row['amount'] < 0 && ($keyword = $this->keyword($row['label']))) {
                $planned = $nearby->first(fn (MoneyTransaction $t) => ! isset($used[$t->id]) && $t->source === 'recurring' && $t->bank_ref === null && $t->amount < 0
                    && $this->sameMerchant($keyword, $recurringKeywords[$t->recurring_id] ?? [])
                    && abs($t->occurred_on->diffInDays(Carbon::parse($row['date']), false)) <= 6
                    && $row['amount'] >= $t->amount * 2 && $row['amount'] <= $t->amount / 2);
                if ($planned) {
                    $used[$planned->id] = true;
                    $status = 'price';
                    $similar = '« '.$planned->label.' » était prévu à '.Money::format(-$planned->amount).' le '.$planned->occurred_on->format('d/m').' : nouveau prix, les Fixes seront mis à jour.';
                    $extra = ['replaces' => $planned->id, 'recurring_id' => $planned->recurring_id, 'old_amount' => $planned->amount, 'planned_category' => $planned->category_id];
                }
            }
            $categoryId = $this->guess($row['label'], $rules) ?? ($extra['planned_category'] ?? null);
            [$scope, $hint] = $this->guessScope($row['label'], $categoryId, $account, $scopeRules, $categoryScopes);
            $preview[] = [
                'date' => $row['date'],
                'label' => $row['label'],
                'amount' => $row['amount'],
                'hash' => $hashes[$i],
                'status' => $status,
                'category_id' => $categoryId,
                'similar' => $similar,
                'scope' => $scope,
                'scope_hint' => $hint,
                'guessed' => (bool) ($row['guessed'] ?? false),
            ] + $extra;
        }

        return $preview;
    }

    /**
     * Mots-clés de chaque dépense fixe : son nom, et les commerçants de ses prélèvements déjà importés.
     *
     * @param  list<int>  $ids
     * @return array<int, list<string>>
     */
    private function recurringKeywords(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $map = [];
        foreach (MoneyRecurring::query()->whereIn('id', $ids)->get(['id', 'label']) as $recurring) {
            $map[$recurring->id] = array_filter([$this->keyword($recurring->label)]);
        }
        foreach (MoneyTransaction::query()->whereIn('recurring_id', $ids)->whereIn('source', ['import', 'banque'])->latest('occurred_on')->limit(200)->get(['recurring_id', 'label']) as $t) {
            $map[$t->recurring_id][] = $this->keyword($t->label);
        }

        return array_map(fn ($words) => array_values(array_unique(array_filter($words))), $map);
    }

    /** Opération de la banque qui ressemble à cette dépense fixe : même commerçant, à un prix proche. */
    public function isRecurring(string $label, int $amount, MoneyRecurring $recurring): bool
    {
        $keyword = $this->keyword($label);

        return $keyword !== null && $amount < 0 && $recurring->amount < 0
            && $amount >= $recurring->amount * 2 && $amount <= $recurring->amount / 2
            && $this->sameMerchant($keyword, $this->recurringKeywords([$recurring->id])[$recurring->id] ?? []);
    }

    /**
     * Abonnement prélevé à un autre prix : la dépense fixe prend le nouveau. Retourne le changement, null si le prix est le même.
     *
     * @return array{id: int, label: string, old: int, new: int, on: string}|null
     */
    public function newPrice(?MoneyRecurring $recurring, int $amount): ?array
    {
        if (! $recurring || $recurring->amount === $amount) {
            return null;
        }
        $change = ['id' => $recurring->id, 'label' => $recurring->label, 'old' => $recurring->amount, 'new' => $amount, 'on' => today()->toDateString()];
        $recurring->update(['amount' => $amount]);

        return $change;
    }

    /** @param  list<array{id: int, label: string, old: int, new: int, on: string}>  $changes */
    public function rememberPrices(array $changes): void
    {
        if ($changes !== []) {
            $settings = app(Settings::class);
            $settings->set(['subscriptions.price_changes' => array_slice([...(array) $settings->get('subscriptions.price_changes', []), ...$changes], -20)]);
        }
    }

    /** « netflix com » et « netflix » : même commerçant (même mot-clé, ou même premier mot). */
    private function sameMerchant(string $keyword, array $known): bool
    {
        $first = explode(' ', $keyword)[0];
        foreach ($known as $candidate) {
            if ($candidate === $keyword || (strlen($first) >= 3 && explode(' ', $candidate)[0] === $first)) {
                return true;
            }
        }

        return false;
    }

    /** Retient « mot du libellé → catégorie » pour les prochains imports. */
    public function learn(string $label, int $categoryId): void
    {
        $keyword = $this->keyword($label);
        if ($keyword !== null) {
            MoneyRule::query()->updateOrCreate(['keyword' => $keyword], ['category_id' => $categoryId]);
        }
    }

    /**
     * Perso ou pro ? D'abord ce qui a été appris (« point p » → pro), puis la catégorie
     * (Matériaux → pro, Courses → perso), sinon le compte. Retourne [perso|pro, rule|category|account].
     *
     * @param  Collection<int, MoneyScopeRule>  $rules
     * @param  Collection<int, string>  $categoryScopes
     * @return array{0: string, 1: string}
     */
    public function guessScope(string $label, ?int $categoryId, MoneyAccount $account, Collection $rules, Collection $categoryScopes): array
    {
        $normalized = $this->searchable($label);
        foreach ($rules as $rule) {
            if (str_contains($normalized, ' '.$rule->keyword.' ')) {
                return [$rule->scope, 'rule'];
            }
        }
        $fromCategory = $categoryId ? ($categoryScopes[$categoryId] ?? null) : null;
        if (in_array($fromCategory, ['perso', 'pro'], true)) {
            return [$fromCategory, 'category'];
        }

        return [$account->scope, 'account'];
    }

    /** Retient « mot du libellé → perso ou pro » pour les prochaines fois. */
    public function learnScope(string $label, string $scope): void
    {
        $keyword = $this->keyword($label);
        if ($keyword !== null && in_array($scope, ['perso', 'pro'], true)) {
            MoneyScopeRule::query()->updateOrCreate(['keyword' => $keyword], ['scope' => $scope]);
        }
    }

    /** Règles perso / pro, les plus précises d'abord. */
    public function scopeRules(): Collection
    {
        return MoneyScopeRule::query()->get()->sortByDesc(fn (MoneyScopeRule $rule) => strlen($rule->keyword))->values();
    }

    /** @return list<string> mots utiles du libellé, sans « CB », « PRLV », « de »… ni lettre seule */
    private function words(string $label): array
    {
        return array_values(array_filter(
            preg_split('/[^a-z]+/', Str::of($label)->ascii()->lower()->value()) ?: [],
            fn ($word) => strlen($word) >= 2 && ! in_array($word, self::NOISE, true) && ! preg_match('/^x+$/', $word),
        ));
    }

    /**
     * Texte où chercher un mot-clé : le libellé entier, puis ses mots utiles. « POINT P PARIS »
     * retient « point paris », qui ne se lit d'un trait que dans le second.
     */
    private function searchable(string $label): string
    {
        return ' '.implode(' ', preg_split('/[^a-z]+/', Str::of($label)->ascii()->lower()->value()) ?: []).' | '.implode(' ', $this->words($label)).' ';
    }

    /** Mot-clé du commerçant : « CB CARREFOUR MARKET 05/10 » → « carrefour market ». */
    public function keyword(string $label): ?string
    {
        $keyword = implode(' ', array_slice($this->words($label), 0, 2));

        return strlen($keyword) >= 3 ? substr($keyword, 0, 60) : null;
    }

    /** @param  Collection<int, MoneyRule>  $rules */
    public function guess(string $label, Collection $rules): ?int
    {
        $normalized = $this->searchable($label);
        foreach ($rules as $rule) {
            if (str_contains($normalized, ' '.$rule->keyword.' ')) {
                return $rule->category_id;
            }
        }

        return null;
    }

    /** Règles, les plus précises (mots-clés les plus longs) d'abord. */
    public function rules(): Collection
    {
        return MoneyRule::query()->get()->sortByDesc(fn (MoneyRule $rule) => strlen($rule->keyword))->values();
    }

    /** @param  array{date: string, label: string, amount: int, fitid?: ?string}  $row */
    public function hash(MoneyAccount $account, array $row): string
    {
        $key = ! empty($row['fitid'])
            ? 'fitid|'.$row['fitid']
            : $row['date'].'|'.$row['amount'].'|'.Str::of($row['label'])->ascii()->lower()->squish()->value();

        return hash('sha256', $account->id.'|'.$key);
    }

    private function toUtf8(string $content): string
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        // UTF-16 (export « Texte Unicode » d'Excel), avec ou sans marque au début.
        $start = substr($content, 0, 200);
        if (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
            return mb_convert_encoding(substr($content, 2), 'UTF-8', $content[0] === "\xFF" ? 'UTF-16LE' : 'UTF-16BE');
        }
        if (substr_count($start, "\0") > strlen($start) / 4) {
            return mb_convert_encoding($content, 'UTF-8', $start[0] === "\0" ? 'UTF-16BE' : 'UTF-16LE');
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }

    /** Lignes d'un relevé qui ne sont pas des opérations. */
    private const PDF_SKIP = '/^\s*(ancien |nouveau )?solde\b|^\s*(total|totaux|sous[- ]total)\s*(des|du|de|operations|mouvements|debits?|credits?|periode|mensuel|:|$)|^\s*(report|a reporter|reporte)\b|\bsolde (crediteur|debiteur|au|precedent|en votre faveur|initial|final)\b|\btotal des (operations|mouvements)\b|^\s*(opening|closing|starting|ending|previous|current|available|final) balance\b|^\s*balance\b|\bbalance (brought|carried) forward\b/';

    /** Mois en lettres, français ou anglais (« 5 oct. », « 05 OCTOBRE 2026 », « 5 Aug 2026 ») ; pas le début d'un nom (« 12 MARTIN »). */
    private const MONTH_PATTERN = '(janvier|january|janv|jan|f[ée]vrier|february|f[ée]vr|f[ée]v|feb|mars|march|mar|avril|april|avr|apr|mai|may|juin|june|jun|juillet|juil|july|jul|ao[uû]t|august|aou|aug|septembre|september|sept|sep|octobre|october|oct|novembre|november|nov|d[ée]cembre|december|d[ée]c)(?!\p{L})\.?';

    /**
     * Pourquoi le dernier relevé PDF n'a rien donné : password (mot de passe à l'ouverture),
     * unreadable (fichier abîmé), no_text (scan, photo), layout (lignes non reconnues).
     */
    public ?string $pdfIssue = null;

    /**
     * Contrôle du dernier relevé PDF avec ses propres soldes : « ok » (ancien solde +
     * opérations = nouveau solde, au centime) ou « gap » (écart). null : pas de solde trouvé.
     *
     * @var array{status: string, gap: int, open: ?int, close: ?int, close_on: ?string, fixed: int}|null
     */
    public ?array $pdfCheck = null;

    /**
     * Ce qui a été vu dans le dernier relevé PDF, sans montant ni libellé (pour le dépannage).
     *
     * @var array<string, mixed>
     */
    public array $pdfReport = [];

    /**
     * Relevé PDF : les lignes qui commencent par une date et finissent par un montant. Le
     * sens (sortie ou entrée) vient de la colonne Débit / Crédit, sinon du signe, sinon du
     * libellé (« VIR SEPA RECU », « REMISE »…) : à vérifier dans l'aperçu. Les relevés
     * protégés (chiffrés, sans mot de passe pour les ouvrir) sont d'abord déchiffrés.
     *
     * @return list<array{date: string, label: string, amount: int, fitid: null, guessed: bool}>
     */
    private function parsePdf(string $content, string $password = ''): array
    {
        $this->pdfReport = ['protection' => PdfDecryptor::isEncrypted($content) ? PdfDecryptor::describe($content) : null];
        if ($this->pdfReport['protection'] !== null) {
            $decrypted = PdfDecryptor::decrypt($content, $password);
            if ($decrypted === null) {
                $this->pdfIssue = 'password';

                return [];
            }
            $content = $decrypted;
        }
        try {
            $config = new PdfConfig;
            $config->setFontSpaceLimit(-180); // resserrement de lettres (« CAR TE ») : pas une espace
            $config->setDataTmFontInfoHasToBeIncluded(true);
            $pdf = (new PdfParser([], $config))->parseContent($content);
            $pages = $pdf->getPages();
        } catch (\Throwable) {
            $this->pdfIssue = 'unreadable';

            return [];
        }
        $details = $pdf->getDetails();
        $this->pdfReport += [
            'producer' => Str::limit(trim(($details['Producer'] ?? '').' / '.($details['Creator'] ?? ''), ' /'), 80) ?: null,
            'pages' => count($pages),
        ];

        // Le texte, ligne par ligne (même hauteur sur la page), de gauche à droite.
        $lines = [];
        $text = '';
        $pieces = 0;
        foreach ($pages as $pageIndex => $page) {
            $rows = [];
            $pieces0 = $pieces;
            $singles = 0;
            // Texte de la page, et des blocs qu'elle affiche (certains relevés y mettent tout le tableau).
            $data = [];
            foreach ([$page, ...$this->pdfFormPages($page)] as $source) {
                try {
                    $data = [...$data, ...$source->getDataTm()];
                } catch (\Throwable) {
                    // Bloc illisible : ignoré.
                }
            }
            foreach ($data as $item) {
                $value = trim(preg_replace('/[ \t\r\n]+/', ' ', (string) ($item[1] ?? '')) ?? '');
                $blank = $value === '';
                if ($blank && (string) ($item[1] ?? '') === '') {
                    continue;
                }
                $pieces += $blank ? 0 : 1;
                $singles += ! $blank && mb_strlen($value) === 1 ? 1 : 0;
                $y = (float) $item[0][5];
                $key = null;
                foreach (array_keys($rows) as $existing) {
                    if (abs((float) $existing - $y) <= 2.5) {
                        $key = $existing;
                        break;
                    }
                }
                $key ??= (string) $y;
                $size = abs((float) ($item[3] ?? 0)) * max(abs((float) $item[0][0]), abs((float) $item[0][1]));
                $rows[$key][] = [(float) $item[0][4], $value, $size, (string) $item[1]];
            }
            uksort($rows, fn ($a, $b) => (float) $b <=> (float) $a);
            // Page écrite lettre par lettre : les mots sont reformés d'après les écarts.
            $glyphs = $singles >= 0.6 * max(1, $pieces - $pieces0);
            foreach ($rows as &$items) {
                usort($items, fn ($a, $b) => $a[0] <=> $b[0]);
            }
            unset($items);
            $widths = $glyphs ? $this->pdfGlyphWidths($rows) : [];
            foreach ($rows as $y => $items) {
                if (! $glyphs) {
                    $items = array_values(array_filter($items, fn ($item) => $item[1] !== ''));
                }
                $items = $glyphs ? $this->mergePdfGlyphs($items, $widths) : $this->joinPdfWords($items);
                if ($items !== []) {
                    $lines[] = ['y' => (float) $y, 'page' => $pageIndex, 'items' => $this->splitPdfItems($items)];
                    $text .= ' '.implode(' ', array_column($items, 1));
                }
            }
        }
        // Texte entier (il comprend aussi les blocs que la lecture ligne par ligne ne voit pas).
        try {
            $fullText = $pdf->getText();
        } catch (\Throwable) {
            $fullText = '';
        }
        $this->pdfReport['pieces'] = $pieces;
        $this->pdfReport['characters'] = mb_strlen(trim($fullText.$text));
        if ($this->pdfReport['characters'] < 20) {
            $this->pdfIssue = 'no_text';

            return [];
        }

        $this->pdfDots = $this->pdfUsesDots($fullText."\n".$text);
        $endDate = $this->pdfEndDate($text.' '.$fullText);

        // Plusieurs lectures, de la plus stricte à la plus souple : la première dont le total
        // tombe juste avec les soldes du relevé est gardée ; sinon la première qui trouve des opérations.
        $sorted = implode("\n", array_map(fn ($line) => implode("\t", array_column($line['items'], 1)), $lines));
        $readings = [
            fn () => $this->pdfRowsFromLines($lines, $endDate),
            fn () => $this->pdfRowsFromText($fullText, $endDate),
            fn () => $this->pdfRowsFromText($sorted, $endDate),
            fn () => $this->pdfRowsFromLines($lines, $endDate, true),
            fn () => $this->pdfRowsFromText($sorted, $endDate, true),
        ];
        $rows = [];
        $check = null;
        foreach ($readings as $reading) {
            $found = $reading();
            if ($found === []) {
                continue;
            }
            $this->pdfCheck = null;
            $found = $this->pdfVerify($found, $lines, $endDate);
            $right = ($this->pdfCheck['status'] ?? null) === 'ok';
            if ($right || $rows === [] || ($check === null && count($found) > max(1.5 * count($rows), count($rows) + 2))) {
                [$rows, $check] = [$found, $this->pdfCheck];
            }
            if ($right) {
                break;
            }
        }
        $this->pdfCheck = $check;
        if ($rows === []) {
            $this->pdfIssue = 'layout';
            $this->pdfReport['shapes'] = $this->pdfShapes($lines, $fullText);
        }

        return $rows;
    }

    /** Montants écrits avec un point (« €45.20 », « 1,200.00 ») plutôt qu'une virgule, dans le dernier PDF. */
    private bool $pdfDots = false;

    private function pdfUsesDots(string $text): bool
    {
        $commas = preg_match_all('/\d ?, ?\d{2}(?!\d)/', $text);
        $dots = preg_match_all('/(?:[€+\-−–] ?|\d[ ,\x{00A0}\x{202F}]\d{3}|\b(?:3[2-9]|[4-9]\d|\d{3}))(?<!\.)\d*\.\d{2}(?![\d.])|\d\.\d{2} ?(?:€|EUR)/u', $text);

        return $dots > $commas;
    }

    /** Fin du relevé (« … au 31/10/2026 », « 31 octobre 2026 ») : la date la plus tardive, sans dépasser aujourd'hui. */
    private function pdfEndDate(string $text): Carbon
    {
        $dates = [];
        preg_match_all('/\b(\d{2})[\/. ](\d{2})[\/. ](\d{4})\b/', $text, $numbers, PREG_SET_ORDER);
        preg_match_all('/\b(\d{1,2})(?:er)?\s+'.self::MONTH_PATTERN.'\s+(\d{4})\b/iu', $text, $words, PREG_SET_ORDER);
        preg_match_all('/\b(\d{4})-(\d{2})-(\d{2})\b/', $text, $iso, PREG_SET_ORDER);
        foreach ([...array_map(fn ($m) => [$m[3], $m[2], $m[1]], $numbers), ...array_map(fn ($m) => [$m[3], StatementWords::month($m[2]), $m[1]], $words), ...array_map(fn ($m) => [$m[1], $m[2], $m[3]], $iso)] as [$year, $month, $day]) {
            if ((int) $year >= 2000 && checkdate((int) $month, (int) $day, (int) $year)) {
                $dates[] = sprintf('%04d-%02d-%02d', $year, $month, $day);
            }
        }
        $dates = array_filter($dates, fn ($date) => $date <= today()->addDays(7)->toDateString());

        return $dates === [] ? today() : Carbon::parse(max($dates));
    }

    /**
     * Contrôle des opérations avec les soldes écrits sur le relevé : colonne « Solde » de
     * chaque ligne, ou ancien et nouveau solde. Si tout tombe juste, plus rien n'est à
     * deviner ; si une seule opération au sens incertain explique l'écart, elle est retournée.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{y: float, page: int, items: list<array{0: float, 1: string}>}>  $lines
     * @return list<array{date: string, label: string, amount: int, fitid: null, guessed: bool}>
     */
    private function pdfVerify(array $rows, array $lines, Carbon $endDate): array
    {
        $done = fn (array $rows) => array_map(fn ($r) => array_diff_key($r, ['sure' => 1, 'balance' => 1, 'extra' => 1]), $rows);
        if ($rows === []) {
            return [];
        }
        $rows = $this->pdfVerifyColumn($rows);
        $balances = $this->pdfBalances($lines, $endDate);
        [$open, $close] = $this->pdfOpenClose($balances);
        $sum = array_sum(array_column($rows, 'amount'));
        if ($open === null || $close === null) {
            return $done($rows);
        }

        $fixed = 0;
        $matches = fn (int $total) => collect($balances)->contains(fn ($a, $i) => collect($balances)->contains(fn ($b, $j) => $i !== $j && $b['amount'] === $a['amount'] + $total));
        if (! $matches($sum)) {
            // Écart : le double d'une opération (ou de deux) comptée dans le mauvais sens ?
            $gap = $close['amount'] - $open['amount'] - $sum;
            $unsure = array_filter($rows, fn ($r) => ! $r['sure']);
            $wrong = $gap % 2 === 0 ? $this->pdfWrongWay(array_map(fn ($r) => $r['amount'], $unsure), intdiv(-$gap, 2)) : [];
            foreach ($wrong as $index) {
                $rows[$index]['amount'] = -$rows[$index]['amount'];
            }
            $fixed = count($wrong);
            $sum = array_sum(array_column($rows, 'amount'));
        }
        $ok = $matches($sum);
        $this->pdfCheck = [
            'status' => $ok ? 'ok' : 'gap', 'gap' => $ok ? 0 : $close['amount'] - $open['amount'] - $sum,
            'open' => $open['amount'], 'close' => $close['amount'], 'close_on' => $close['on'], 'fixed' => $fixed,
        ];

        return $done($ok ? array_map(fn ($r) => ['guessed' => false] + $r, $rows) : $rows);
    }

    /**
     * Relevé avec le solde après chaque opération : d'une ligne à l'autre, il donne le sens.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function pdfVerifyColumn(array $rows): array
    {
        $n = count($rows);
        if ($n < 3 || in_array(null, array_column($rows, 'balance'), true) || count(array_column($rows, 'balance')) < $n) {
            return $rows;
        }
        // Du plus ancien au plus récent (la ligne d'avant est au-dessus), ou l'inverse.
        foreach ([-1, 1] as $before) {
            $signed = $rows;
            for ($i = 0; $i < $n; $i++) {
                $previous = $rows[$i + $before]['balance'] ?? null;
                if ($previous === null) {
                    continue;
                }
                $move = $rows[$i]['balance'] - $previous;
                // Frais prélevés en plus (« −100,00 | 1,50 | solde ») : compris dans l'opération.
                $extra = $rows[$i]['extra'] ?? 0;
                if (abs($move) !== abs($rows[$i]['amount']) && ($extra === 0 || abs(abs($move) - abs($rows[$i]['amount'])) !== $extra)) {
                    continue 2;
                }
                $signed[$i] = ['amount' => $move, 'sure' => true, 'guessed' => false] + $rows[$i];
            }
            $latest = $before === -1 ? $rows[$n - 1] : $rows[0];
            $this->pdfCheck = ['status' => 'ok', 'gap' => 0, 'open' => null, 'close' => $latest['balance'], 'close_on' => $latest['date'], 'fixed' => 0];

            return $signed;
        }

        return $rows;
    }

    /**
     * Les soldes écrits sur le relevé (« Ancien solde créditeur au 30/09 : 812,44 »).
     *
     * @return list<array{amount: int, on: ?string, text: string}>
     */
    private function pdfBalances(array $lines, Carbon $endDate): array
    {
        $found = [];
        $columns = null;
        foreach ($lines as $line) {
            $index = $this->pdfAmountIndex($line['items'], 0);
            if ($index === null || $this->takePdfDate($line['items']) !== null) {
                $columns = $this->pdfColumns($line['items']) ?? $columns;

                continue;
            }
            $text = Str::of(implode(' ', array_column($line['items'], 1)))->ascii()->lower()->value();
            if (! preg_match('/\b(solde|balance)\b/', $text) || preg_match('/\b(moyen|autoris|franc|decouvert|average|available|disponible)/', $text)) {
                continue;
            }
            $item = $line['items'][$index];
            $sign = $this->pdfSign($item[1], '') ?? match (true) {
                str_contains($text, 'debiteur') => -1,
                str_contains($text, 'crediteur') || $columns === null => 1,
                // Négatif seulement s'il est vraiment écrit dans la colonne Débit (pas sous le tableau).
                default => abs($this->pdfCenter($item) - $columns['debit']) < min(40, abs($this->pdfCenter($item) - $columns['credit'])) ? -1 : 1,
            };
            $on = null;
            if (preg_match('/\b(\d{2})[\/.](\d{2})(?:[\/.](\d{4}|\d{2}))?\b/', $text, $d)) {
                $on = $this->pdfDate((int) $d[1], (int) $d[2], isset($d[3]) ? (int) $d[3] : null, $endDate);
            }
            $found[] = ['amount' => $sign * abs((int) $this->pdfCents($item[1])), 'on' => $on, 'text' => $text];
        }

        return $found;
    }

    /** @return array{0: ?array{amount: int, on: ?string}, 1: ?array{amount: int, on: ?string}} ancien et nouveau solde */
    private function pdfOpenClose(array $balances): array
    {
        if (count($balances) < 2) {
            return [null, null];
        }
        $all = collect($balances);
        $open = $all->first(fn ($b) => preg_match('/ancien|precedent|initial|anterieur|debut|ouverture|opening|starting|previous|brought/', $b['text']));
        $close = $all->last(fn ($b) => preg_match('/nouveau|final|\bfin\b|cloture|closing|ending|carried/', $b['text']));
        $dated = $all->whereNotNull('on')->sortBy('on');
        if ($dated->pluck('on')->unique()->count() > 1) {
            $open ??= $dated->first();
            $close ??= $dated->last();
        }
        $open ??= $all->first();
        $close ??= $all->last();

        return $open === $close ? [null, null] : [$open, $close];
    }

    /**
     * L'opération (ou les deux) dont le total fait exactement $total ; rien s'il y a plusieurs réponses possibles.
     *
     * @param  array<int, int>  $amounts
     * @return list<int>
     */
    private function pdfWrongWay(array $amounts, int $total): array
    {
        $single = array_keys($amounts, $total, true);
        if ($single !== []) {
            return count($single) === 1 ? $single : [];
        }
        $pairs = [];
        $keys = array_keys($amounts);
        foreach ($keys as $k => $i) {
            foreach (array_slice($keys, $k + 1) as $j) {
                if ($total === $amounts[$i] + $amounts[$j]) {
                    $pairs[] = [$i, $j];
                    if (count($pairs) > 1) {
                        return [];
                    }
                }
            }
        }

        return $pairs[0] ?? [];
    }

    /**
     * Blocs de texte (« Form XObject ») qu'affiche une page, relus comme des pages à part :
     * un relevé ré-imprimé en PDF (iPhone : Partager → Imprimer) met souvent tout dedans.
     *
     * @return list<PdfPage>
     */
    private function pdfFormPages(PdfPage $page): array
    {
        try {
            $forms = [];
            foreach ($page->getXObjects() as $form) {
                if ($form instanceof PdfForm) {
                    $forms[spl_object_id($form)] = $form;
                }
            }
            $pages = [];
            foreach ($forms as $form) {
                $document = $form->getDocument();
                $content = new PDFObject($document, new PdfHeader([], $document), (string) $form->getContent(), $form->getConfig());
                $pages[] = new PdfPage($document, new PdfHeader(['Contents' => $content, 'Resources' => $form->get('Resources')], $document), null, $form->getConfig());
            }

            return $pages;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Opérations d'après la position des textes sur la page (colonnes Débit / Crédit…).
     * Lecture souple : date n'importe où sur la ligne, ou écrite une fois au-dessus d'un groupe.
     *
     * @param  list<array{y: float, page: int, items: list<array{0: float, 1: string}>}>  $lines
     * @return list<array{date: string, label: string, amount: int, fitid: null, guessed: bool}>
     */
    private function pdfRowsFromLines(array $lines, Carbon $endDate, bool $loose = false): array
    {
        $day0 = null;
        $columns = null;
        $result = [];
        $orphans = [];
        $dated = 0;
        foreach ($lines as $line) {
            $items = $line['items'];
            $date = $this->takePdfDate($items, $loose);
            if ($loose && $date !== null && $date[3] === []) {
                $day0 = $date; // « Lundi 5 octobre 2026 » : la date des lignes en dessous

                continue;
            }
            if ($loose && $date === null) {
                $date = $this->pdfDateInside($items) ?? ($day0 !== null && $this->pdfAmountIndex($items, 0) !== null ? [$day0[0], $day0[1], $day0[2], $items] : null);
            }
            if ($date === null) {
                $plain = Str::of(implode(' ', array_column($items, 1)))->ascii()->lower()->value();
                if ($this->pdfAmountIndex($items, 0) === null) {
                    // En-tête du tableau : où sont les colonnes Débit et Crédit.
                    if ($found = $this->pdfColumns($items)) {
                        $columns = $found;
                        $this->pdfReport['header'] = true;

                        continue;
                    }
                    // Morceau de libellé sur sa propre ligne : rattaché ensuite à l'opération la plus proche.
                    if (! preg_match(self::PDF_SKIP, $plain) && ! preg_match('/^(date de valeur|value date|valeur)\b|^\d{1,2}[:h]\d{2}(:\d{2})?$/', $plain)) {
                        $orphans[] = ['y' => $line['y'], 'x' => $items[0][0], 'page' => $line['page'], 'text' => implode(' ', array_column($items, 1))];
                    }
                }

                continue;
            }
            $dated++;
            [$day, $month, $year, $items] = $date;
            // Deuxième date (date de valeur) : ignorée.
            if ($second = $this->takePdfDate($items, $loose)) {
                $items = $second[3];
            }
            $amountIndex = $this->pdfAmountIndex($items, 0);
            if ($amountIndex === null) {
                continue;
            }
            // « 0,00 | 1 200,00 | solde » : la colonne vide est écrite à zéro.
            $second = $this->pdfAmountIndex($items, $amountIndex + 1);
            if ($second !== null && $this->pdfCents($items[$amountIndex][1]) === 0 && $this->pdfAmountIndex($items, $second + 1) !== null) {
                array_splice($items, $amountIndex, 1);
            }
            $amountItem = $items[$amountIndex];
            $labelItems = array_slice($items, 0, $amountIndex);
            // Date de valeur placée après le libellé (« … 03.10 45,20 ») : ignorée aussi.
            while ($labelItems !== [] && preg_match('/^\d{1,2}[\/.\-]\d{1,2}(?:[\/.\-]\d{2,4})?$/', end($labelItems)[1])) {
                array_pop($labelItems);
            }
            $label = trim(implode(' ', array_column($labelItems, 1)));
            $plain = ' '.Str::of($label)->ascii()->lower()->value().' ';
            if (preg_match(self::PDF_SKIP, $plain)) {
                continue;
            }
            $cents = abs((int) $this->pdfCents($amountItem[1]));
            $full = $this->pdfDate($day, $month, $year, $endDate);
            if ($cents === 0 || $full === null) {
                continue;
            }
            $result[] = [
                'date' => $full, 'before' => [], 'label' => $label, 'after' => [],
                'raw' => $amountItem[1], 'center' => $this->pdfCenter($amountItem), 'columns' => $columns,
                'balance' => $this->pdfRowBalance($items, $amountIndex),
                'extra' => $this->pdfRowExtra($items, $amountIndex),
                'y' => $line['y'], 'page' => $line['page'], 'x' => $labelItems !== [] ? $labelItems[0][0] : null,
            ];
        }
        $this->pdfReport['dated_lines'] = $dated;

        // Lignes de libellé seules : à l'opération la plus proche sur la page (celle du dessus si égalité).
        foreach ($orphans as $orphan) {
            $best = null;
            foreach ($result as $k => $row) {
                if ($row['page'] !== $orphan['page'] || ($row['x'] !== null && abs($row['x'] - $orphan['x']) > 40)) {
                    continue;
                }
                $distance = abs($row['y'] - $orphan['y']) + ($row['y'] < $orphan['y'] ? 3 : 0);
                if ($distance <= 16 && ($best === null || $distance < $best[1])) {
                    $best = [$k, $distance];
                }
            }
            if ($best !== null && count($result[$best[0]]['before']) + count($result[$best[0]]['after']) < 2) {
                $result[$best[0]][$result[$best[0]]['y'] < $orphan['y'] ? 'before' : 'after'][] = $orphan['text'];
            }
        }

        $rows = [];
        foreach ($result as $row) {
            $label = Str::squish(implode(' ', [...$row['before'], $row['label'], ...$row['after']]));
            if ($label === '') {
                continue;
            }
            $sign = $this->pdfSign($row['raw'], $label);
            if ($sign === null && $row['columns']) {
                $sign = abs($row['center'] - $row['columns']['credit']) < abs($row['center'] - $row['columns']['debit']) ? 1 : -1;
            }
            $rows[] = ['date' => $row['date'], 'label' => $label, 'raw' => $row['raw'], 'sign' => $sign, 'balance' => $row['balance'], 'extra' => $row['extra']];
        }

        return $this->pdfSignedRows($rows);
    }

    /** Montant écrit entre l'opération et le solde (des frais), 0 s'il n'y en a pas. */
    private function pdfRowExtra(array $items, int $amountIndex): int
    {
        $next = $this->pdfAmountIndex($items, $amountIndex + 1);

        return $next !== null && $this->pdfAmountIndex($items, $next + 1) !== null ? abs((int) $this->pdfCents($items[$next][1])) : 0;
    }

    /** Solde écrit au bout de la ligne, après le montant de l'opération. */
    private function pdfRowBalance(array $items, int $amountIndex): ?int
    {
        // Le dernier de la ligne : entre les deux, il peut y avoir des frais.
        $balance = null;
        while (($amountIndex = $this->pdfAmountIndex($items, $amountIndex + 1)) !== null) {
            $balance = $this->pdfCents($items[$amountIndex][1]);
        }

        return $balance;
    }

    /**
     * Montants sans signe : si le relevé marque ses sorties d'un « − », ce sont des entrées ;
     * sinon le libellé décide (pdfRow).
     *
     * @param  list<array{date: string, label: string, raw: string, sign: ?int, balance?: ?int}>  $rows
     * @return list<array{date: string, label: string, amount: int, fitid: null, guessed: bool, sure: bool, balance: ?int}>
     */
    private function pdfSignedRows(array $rows): array
    {
        $marked = in_array(-1, array_column($rows, 'sign'), true) && ! in_array(1, array_column($rows, 'sign'), true);

        return array_map(fn ($row) => $this->pdfRow($row['date'], $row['label'], $row['raw'], $row['sign'] ?? ($marked ? 1 : null))
            + ['sure' => $row['sign'] !== null, 'balance' => $row['balance'] ?? null, 'extra' => $row['extra'] ?? 0], $rows);
    }

    /**
     * Opérations d'après le texte entier, ligne après ligne : une date ouvre une opération,
     * le premier montant la ferme (le libellé peut tenir sur plusieurs lignes).
     *
     * @return list<array{date: string, label: string, amount: int, fitid: null, guessed: bool}>
     */
    private function pdfRowsFromText(string $text, Carbon $endDate, bool $loose = false): array
    {
        $rows = [];
        $current = null;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $parts = array_values(array_filter(array_map('trim', preg_split('/\t+| {2,}/u', $line) ?: []), fn ($p) => $p !== ''));
            if ($parts === []) {
                continue;
            }
            $items = $this->splitPdfItems(array_map(fn ($part, $i) => [(float) $i * 100, $part], $parts, array_keys($parts)));
            if ($date = $this->takePdfDate($items, $loose)) {
                [$day, $month, $year, $items] = $date;
                if ($second = $this->takePdfDate($items, $loose)) {
                    $items = $second[3];
                }
                $current = ['date' => $this->pdfDate($day, $month, $year, $endDate), 'label' => []];
            } elseif ($current === null) {
                continue;
            }
            foreach ($items as $item) {
                if ($this->isPdfAmount($item[1])) {
                    $label = Str::squish(implode(' ', $current['label']));
                    $plain = ' '.Str::of($label)->ascii()->lower()->value().' ';
                    if ($current['date'] && $label !== '' && ! preg_match(self::PDF_SKIP, $plain) && $this->pdfCents($item[1])) {
                        $rows[] = ['date' => $current['date'], 'label' => $label, 'raw' => $item[1], 'sign' => $this->pdfSign($item[1], $label)];
                    }
                    $current = null;
                    break;
                }
                if (! preg_match('/^\d{1,2}[\/.\-]\d{1,2}(?:[\/.\-]\d{2,4})?$/', $item[1]) && count($current['label']) < 4) {
                    $current['label'][] = $item[1];
                }
            }
        }

        return $this->pdfSignedRows($rows);
    }

    /** @return array{date: string, label: string, amount: int, fitid: null, guessed: bool} */
    private function pdfRow(string $date, string $label, string $raw, ?int $sign): array
    {
        return [
            'date' => $date,
            'label' => mb_substr($label, 0, 160),
            'amount' => ($sign ?? StatementWords::sign($label)) * abs((int) $this->pdfCents($raw)),
            'fitid' => null,
            'guessed' => true,
        ];
    }

    /** Sens écrit sur le montant (« −45,20 », « + 1 200,00 », « 45,20- ») ; null s'il n'y en a pas. */
    private function pdfSign(string $raw, string $label): ?int
    {
        $raw = trim(preg_replace('/€|EUR|\s/iu', '', $raw) ?? $raw);
        if (preg_match('/^[-−–]|\d-\W*$/u', $raw)) {
            return -1;
        }

        return str_starts_with($raw, '+') ? 1 : null;
    }

    /** Date complète ; l'année manquante est celle de la fin du relevé (l'année d'avant pour décembre sur un relevé de janvier). */
    private function pdfDate(int $day, int $month, ?int $year, Carbon $endDate): ?string
    {
        if ($year === null) {
            $year = $endDate->year - ($month > $endDate->month + 1 ? 1 : 0);
        } elseif ($year < 100) {
            $year += 2000;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * Date en tête de ligne : « 05/10 », « 5.10.26 », « 05/10/2026 », « 5 oct. », « 05 OCTOBRE 2026 ».
     *
     * @param  list<array{0: float, 1: string}>  $items
     * @return array{0: int, 1: int, 2: ?int, 3: list<array{0: float, 1: string}>}|null jour, mois, année, reste de la ligne
     */
    private function takePdfDate(array $items, bool $loose = false): ?array
    {
        if ($items === []) {
            return null;
        }
        if ($loose) {
            // « Lundi 5 octobre » ; « 05 10 » ou « 05 10 2026 » dans leur propre colonne.
            $items[0][1] = trim(preg_replace('/^(lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche|lun|mar|mer|jeu|ven|sam|dim)\.?,?\s+(?=\d)/iu', '', $items[0][1]) ?? $items[0][1]);
            $items[0][1] = preg_replace('/^(\d{2}) (\d{2})(?: (\d{4}|\d{2}))?$/', '$1/$2/$3', $items[0][1]) ?? $items[0][1];
            $items[0][1] = rtrim($items[0][1], '/');
        }
        // Les premiers morceaux bout à bout (« 5 » « oct. » « 2026 » peuvent être séparés).
        $joined = '';
        $bounds = [];
        foreach (array_slice($items, 0, 3) as $i => $item) {
            $start = $joined === '' ? 0 : strlen($joined) + 1;
            $joined .= ($joined === '' ? '' : ' ').$item[1];
            $bounds[$i] = [$start, strlen($joined)];
        }
        if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})(?:[\/.\-](\d{4}|\d{2}))?(?=\s|$)/u', $joined, $m)) {
            $month = (int) $m[2];
        } elseif (preg_match('/^(\d{1,2})(?:er|st|nd|rd|th)?[\s\-]*'.self::MONTH_PATTERN.'(?:,?[\s\-]*(20\d{2}|\d{2}(?=\s|$)))?(?=\s|$)/iu', $joined, $m)) {
            $month = StatementWords::month($m[2]);
            $m[3] = $m[3] ?? '';
        } elseif (preg_match('/^(20\d{2})[\-\/.](\d{2})[\-\/.](\d{2})(?=[\sT]|$)/', $joined, $n)) {
            [$m, $month] = [[$n[0], $n[3], $n[2], $n[1]], (int) $n[2]];
        } elseif (preg_match('/^(\p{L}{3,9})\.? (\d{1,2}),? (\d{4})(?=\s|$)/u', $joined, $n) && StatementWords::month($n[1]) > 0) {
            [$m, $month] = [[$n[0], $n[2], $n[1], $n[3]], StatementWords::month($n[1])]; // « Oct 5, 2026 »
        } else {
            return null;
        }
        if ($month < 1 || $month > 12 || (int) $m[1] < 1 || (int) $m[1] > 31) {
            return null;
        }
        $used = strlen($m[0]);
        // « 05/10/2026 14:32 » : l'heure part avec la date.
        if (preg_match('/^(?:[\sT,]|\s+à\s+|\s+at\s+)*\d{1,2}[:h]\d{2}(?::\d{2}(?:\.\d+)?)?(?:\s?[ap]\.?m\.?)?(?=\s|$)/iu', substr($joined, $used), $time)) {
            $used += strlen($time[0]);
        }
        $rest = [];
        foreach ($items as $i => $item) {
            [$start, $end] = $bounds[$i] ?? [PHP_INT_MAX, PHP_INT_MAX];
            if ($end <= $used) {
                continue;
            }
            if ($start < $used) {
                $remainder = trim(substr($item[1], $used - $start));
                if ($remainder !== '') {
                    $rest[] = [$item[0] + ($used - $start) * 5, $remainder];
                }

                continue;
            }
            $rest[] = $item;
        }

        return [(int) $m[1], $month, ($m[3] ?? '') !== '' ? (int) $m[3] : null, $rest];
    }

    /**
     * Date au milieu de la ligne (« Carrefour | 05.10.2026 | −45,20 € ») : le reste est le libellé et le montant.
     *
     * @param  list<array{0: float, 1: string}>  $items
     * @return array{0: int, 1: int, 2: ?int, 3: list<array{0: float, 1: string}>}|null
     */
    private function pdfDateInside(array $items): ?array
    {
        if ($this->pdfAmountIndex($items, 0) === null) {
            return null;
        }
        foreach ($items as $i => $item) {
            $date = $this->takePdfDate([$item]);
            if ($date !== null && $date[3] === [] && ! $this->isPdfAmount($item[1])) {
                array_splice($items, $i, 1);

                return [$date[0], $date[1], $date[2], $items];
            }
        }

        return null;
    }

    /**
     * En-tête du tableau : position des colonnes des sorties et des entrées
     * (« Débit / Crédit », « Sorties / Entrées », « Retraits / Dépôts »…).
     *
     * @param  list<array{0: float, 1: string}>  $items
     * @return array{debit: float, credit: float}|null
     */
    private function pdfColumns(array $items): ?array
    {
        $debit = $credit = null;
        foreach ($items as $item) {
            $text = str_replace(['money out', 'paid out', 'money in', 'paid in'], ['sorties  ', 'sorties ', 'entrees ', 'entrees'], Str::of($item[1])->ascii()->lower()->value());
            // Un morceau peut contenir plusieurs titres (« Débit Crédit ») : position estimée de chaque mot.
            foreach (preg_split('/\s+/', $text, -1, PREG_SPLIT_OFFSET_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as [$word, $at]) {
                $center = $item[0] + ($at + strlen($word) / 2) * 5;
                if (preg_match('/^(debits?|sorties?|retraits?|sortant|depenses?|withdrawals?|outgoing|outcome)\b/', $word)) {
                    $debit ??= $center;
                } elseif (preg_match('/^(credits?|entrees?|depots?|entrant|recettes?|deposits?|incoming|income)\b/', $word)) {
                    $credit ??= $center;
                }
            }
        }

        return $debit !== null && $credit !== null ? ['debit' => $debit, 'credit' => $credit] : null;
    }

    /**
     * Mot coupé pour resserrer deux lettres (« CAR » « TE » dans un PDF fait par un navigateur ou
     * l'iPhone) : recollé si le morceau suivant commence pile où finit le précédent.
     *
     * @param  list<array{0: float, 1: string, 2: float, 3: string}>  $items  position, texte, taille, texte d'origine (avec ses espaces)
     * @return list<array{0: float, 1: string}>
     */
    private function joinPdfWords(array $items): array
    {
        // Mots placés un par un (aucune espace dans les textes) : rien à recoller.
        $spaced = count(array_filter($items, fn ($item) => preg_match('/\S\s|\s\S/', $item[3]))) > 0;
        $out = [];
        $end = null;
        foreach ($items as [$x, $value, $size, $raw]) {
            if ($spaced && $end !== null && $size > 0 && abs($x - $end) < 0.14 * $size && preg_match('/\p{L}$/u', end($out)[1]) && preg_match('/^\p{L}/u', $value)) {
                $out[count($out) - 1][1] .= (preg_match('/\s$/u', $previous) || preg_match('/^\s/u', $raw) ? ' ' : '').$value;
            } else {
                $out[] = [$x, $value];
            }
            $previous = $raw;
            $end = $x + $size * self::pdfTextWidth($raw);
        }

        return $out;
    }

    /** Largeur approximative d'un texte, en nombre de fois la taille de la police (Helvetica, Arial). */
    private static function pdfTextWidth(string $text): float
    {
        $width = 0;
        foreach (mb_str_split($text) as $char) {
            $width += match (true) {
                (bool) preg_match('/[ .,:;!|\/ilIjft\-]/', $char) => 0.278,
                (bool) preg_match('/[MW%@m]/', $char) => 0.86,
                (bool) preg_match('/[A-HK-Z]/', $char) => 0.69,
                default => 0.556,
            };
        }

        return $width;
    }

    /**
     * Texte écrit lettre par lettre (certains relevés) : les lettres proches sont remises en
     * mots. Une espace : celle du fichier, sinon un écart plus grand que la largeur de la lettre.
     *
     * @param  list<array{0: float, 1: string, 2: float, 3: string}>  $items
     * @param  array<string, float>  $widths
     * @return list<array{0: float, 1: string}>
     */
    private function mergePdfGlyphs(array $items, array $widths): array
    {
        $out = [];
        $end = null;
        $space = false;
        foreach ($items as [$x, $value, $size]) {
            if ($value === '') {
                $space = true; // l'espace est écrite dans le fichier

                continue;
            }
            $em = $size > 0 ? $size : 9.0;
            $gap = $end === null ? INF : ($x - $end) / $em;
            if ($gap > ($space ? 1.1 : 0.9)) {
                $out[] = [$x, $value];
            } else {
                $out[count($out) - 1][1] .= ($space || $gap > 0.17 ? ' ' : '').$value;
            }
            $space = false;
            $end = $x + $em * ($widths[$value] ?? $widths[''] * self::pdfTextWidth($value));
        }

        return $out;
    }

    /**
     * Largeur de chaque lettre de la page (en nombre de fois la taille de la police) : le plus
     * petit écart vu avec la lettre suivante. '' : correction pour les lettres vues une seule fois.
     *
     * @param  array<string, list<array{0: float, 1: string, 2: float, 3: string}>>  $rows
     * @return array<string, float>
     */
    private function pdfGlyphWidths(array $rows): array
    {
        $seen = [];
        $ratios = [];
        foreach ($rows as $items) {
            foreach ($items as $i => [$x, $value, $size]) {
                $next = $items[$i + 1] ?? null;
                if ($next === null || $value === '' || $next[1] === '' || $next[0] <= $x) {
                    continue;
                }
                $advance = ($next[0] - $x) / ($size > 0 ? $size : 9.0);
                $seen[$value][] = $advance;
                $ratios[] = $advance / self::pdfTextWidth($value);
            }
        }
        sort($ratios);
        $widths = ['' => min(2.0, max(0.5, $ratios[intdiv(count($ratios), 2)] ?? 1.0))];
        $least = array_map(fn ($advances) => min($advances), array_filter($seen, fn ($advances) => count($advances) > 1));
        // Police à largeur fixe (Courier…) : la même pour toutes les lettres.
        $sorted = array_values($least);
        sort($sorted);
        $middle = $sorted[intdiv(count($sorted), 2)] ?? 0;
        if (count($least) >= 5 && count(array_filter($least, fn ($w) => abs($w - $middle) < 0.02)) >= 0.7 * count($least)) {
            return ['' => 1.0] + array_map(fn () => $middle, $seen);
        }
        foreach ($least as $value => $width) {
            // Une lettre toujours suivie d'une espace (« g » de « incoming ») n'a que de grands écarts : plafonnée.
            $widths[$value] = min($width, $widths[''] * self::pdfTextWidth((string) $value) + 0.08);
        }

        return $widths;
    }

    /**
     * Morceaux de texte collés (« 02/10 CB CARREFOUR », « CARREFOUR 45,20 ») : séparés ;
     * signe seul devant un montant (« − » « 45,20 ») : rattaché.
     *
     * @param  list<array{0: float, 1: string}>  $items
     * @return list<array{0: float, 1: string}>
     */
    private function splitPdfItems(array $items): array
    {
        $out = [];
        $dec = $this->pdfDots ? '[.,]' : ',';
        foreach ($this->joinPdfNumbers($items) as $index => [$x, $value]) {
            // « 45 , 20 », « 05 . 10 » : écrits avec des espaces.
            $value = preg_replace('/(?<=\d) ([.,\/]) (?=\d\d)/', '$1', $value) ?? $value;
            if ($index === 0 && preg_match('/^(\d{1,2}[\/.]\d{1,2}(?:[\/.]\d{2,4})?)\s+(.+)$/u', $value, $m)) {
                $out[] = [$x, $m[1]];
                $value = $m[2];
                $x += 30;
                if (preg_match('/^(\d{1,2}[\/.]\d{1,2}(?:[\/.]\d{2,4})?)\s+(.+)$/u', $value, $n)) {
                    $out[] = [$x, $n[1]];
                    $value = $n[2];
                    $x += 30;
                }
            }
            if (preg_match('/^(.*\D)\s+((?:[+\-−–]\s?)?€?(?:\d{1,3}(?:[ .\x{00A0}\x{202F}]\d{3})+|\d+)'.$dec.'\d{2}\s*(?:€|EUR)?\s*[^\d\p{L}\s]?)$/u', $value, $m) && ! $this->isPdfAmount($value) && ! preg_match('/[+\-−]$/u', trim($m[1]))) {
                $out[] = [$x, trim($m[1])];
                $out[] = [$x + 6 * mb_strlen($m[1]), $m[2]];

                continue;
            }
            $out[] = [$x, $value];
        }
        // « − » ou « + » seul, puis le montant.
        $merged = [];
        foreach ($out as $item) {
            $last = end($merged);
            if ($last !== false && in_array($last[1], ['-', '+', '−', '–'], true) && $this->isPdfAmount($item[1])) {
                $merged[count($merged) - 1] = [$last[0], $last[1].$item[1]];

                continue;
            }
            $merged[] = $item;
        }

        return $merged;
    }

    /**
     * Montant coupé en morceaux voisins (« 1 » « 200,00 », « 45 » « ,20 ») : recollé.
     *
     * @param  list<array{0: float, 1: string}>  $items
     * @return list<array{0: float, 1: string}>
     */
    private function joinPdfNumbers(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $last = end($out);
            if ($last !== false && 6 * mb_strlen($last[1]) + 6 > $item[0] - $last[0]) {
                if (preg_match('/^[+\-−–]?\s?\d{1,3}(?: \d{3})*$/u', $last[1]) && preg_match('/^\d{3}(?: \d{3})*,\d{2}\b/', $item[1])) {
                    $out[count($out) - 1][1] .= ' '.$item[1];

                    continue;
                }
                if (preg_match('/\d$/', $last[1]) && preg_match('/^,\d{2}\b/', $item[1])) {
                    $out[count($out) - 1][1] .= $item[1];

                    continue;
                }
            }
            $out[] = $item;
        }

        return $out;
    }

    private function isPdfAmount(string $value): bool
    {
        return $this->pdfNumber($value) !== null;
    }

    /**
     * Montant nettoyé (« 45,20 ¨ », « € 1,200.00 », « 89,90 * » → « 45,20 », « 1,200.00 »…), ou null.
     * Avec un point pour les centimes : seulement si le relevé écrit ses montants ainsi (« 05.10 » est une date).
     */
    private function pdfNumber(string $value): ?string
    {
        // Symboles posés après le montant (renvois de bas de page, exonéré de commission…).
        $value = trim(preg_replace('/(?<=[\d€R])[\s\x{00A0}]*[^\d\p{L}€+\-−–\s)]+$|(?<=\d)\s*[þÞ¨]$/u', '', trim($value)) ?? $value);
        $thousands = '\d{1,3}(?:[ .,\'’\x{00A0}\x{202F}\x{2009}]\d{3})+|\d+';
        if (! preg_match('/^(?:€|EUR)?\s?([+\-−–]?)\s?(?:€|EUR)?\s?((?:'.$thousands.')([.,])\d{2})\s*(?:€|EUR|¤)?\s*([+\-−–]?)$/u', $value, $m)) {
            return null;
        }
        if ($m[3] === '.' && ! $this->pdfDots) {
            return null;
        }

        return ($m[1] !== '' ? $m[1] : $m[4]).$m[2];
    }

    private function pdfCents(string $value): ?int
    {
        return $this->amount($this->pdfNumber($value) ?? $value);
    }

    /**
     * Premier montant de la ligne (le suivant, s'il y en a un, est souvent le solde).
     *
     * @param  list<array{0: float, 1: string}>  $items
     */
    private function pdfAmountIndex(array $items, int $from = 1): ?int
    {
        foreach ($items as $i => $item) {
            if ($i >= $from && $this->isPdfAmount($item[1])) {
                return $i;
            }
        }

        return null;
    }

    /** Milieu approximatif d'un morceau de texte (5 points par caractère). */
    private function pdfCenter(array $item): float
    {
        return $item[0] + mb_strlen($item[1]) * 2.5;
    }

    /**
     * Allure des premières lignes, sans les données : lettres → « a », chiffres → « 9 »
     * (« 99/99 aaa aaaaaaaa | 99,99 »), pour comprendre un relevé non reconnu.
     *
     * @param  list<array{y: float, page: int, items: list<array{0: float, 1: string}>}>  $lines
     * @return list<string>
     */
    private function pdfShapes(array $lines, string $fullText): array
    {
        $mask = fn (string $s) => CsvStatement::mask($s);
        $shapes = [];
        foreach ($lines as $line) {
            $shape = implode(' | ', array_map(fn ($item) => $mask($item[1]), $line['items']));
            if (preg_match('/9|d[ée]bit|cr[ée]dit|montant|amount/iu', $shape)) {
                $shapes[] = $shape;
            }
            if (count($shapes) >= 24) {
                break;
            }
        }
        if ($shapes === []) {
            foreach (array_slice(array_filter(preg_split('/\R/u', $fullText) ?: [], fn ($l) => preg_match('/\d/', $l)), 0, 12) as $line) {
                $shapes[] = $mask(str_replace("\t", ' | ', $line));
            }
        }

        return $shapes;
    }

    /** @return list<array{date: string, label: string, amount: int, fitid: ?string}> */
    private function parseOfx(string $content): array
    {
        $rows = [];
        preg_match_all('/<STMTTRN>(.*?)(?:<\/STMTTRN>|(?=<STMTTRN>)|(?=<\/BANKTRANLIST>))/is', $content, $blocks);
        foreach ($blocks[1] as $block) {
            $field = function (string $name) use ($block): ?string {
                return preg_match('/<'.$name.'>([^<\r\n]*)/i', $block, $m) ? trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5)) : null;
            };
            $date = $field('DTPOSTED');
            $amount = Money::parse(str_replace(',', '.', (string) $field('TRNAMT')));
            if (! $date || ! preg_match('/^(\d{4})(\d{2})(\d{2})/', $date, $d) || $amount === null || $amount === 0) {
                continue;
            }
            $label = trim(implode(' ', array_unique(array_filter([$field('NAME'), $field('MEMO')]))));
            $rows[] = [
                'date' => sprintf('%s-%s-%s', $d[1], $d[2], $d[3]),
                'label' => mb_substr($label !== '' ? $label : 'Opération', 0, 160),
                'amount' => $amount,
                'fitid' => $field('FITID') ?: null,
            ];
        }

        return $rows;
    }

    /** @return list<array{date: string, label: string, amount: int, fitid: null, guessed?: bool}> */
    private function parseCsv(string $content): array
    {
        $csv = new CsvStatement;
        $rows = $csv->read($content);
        if ($rows === []) {
            $this->pdfIssue = 'columns';
        }
        $this->pdfReport = $csv->report;

        return $rows;
    }

    private function amount(string $value): ?int
    {
        return CsvStatement::amount($value);
    }
}
