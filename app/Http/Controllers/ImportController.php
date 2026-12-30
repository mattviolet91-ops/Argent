<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ReadsMoneyInput;
use App\Models\MoneyAccount;
use App\Models\MoneyCategory;
use App\Models\MoneyRecurring;
use App\Models\MoneyTag;
use App\Models\MoneyTransaction;
use App\Services\ActivityLogger;
use App\Services\MoneyAlertService;
use App\Services\MoneyImportService;
use App\Services\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Import d'un relevé bancaire en 2 temps : aperçu (lignes reconnues, doublons écartés,
 * catégories proposées), puis import des lignes cochées. Le fichier lu n'est gardé
 * que le temps de l'aperçu, dans le dossier privé.
 */
class ImportController extends Controller
{
    use ReadsMoneyInput;

    private const SESSION_KEY = 'argent.import';

    /** Relevés lus, en attente de validation. */
    public const FOLDER = 'argent-imports';

    public function __construct(private readonly MoneyImportService $importer) {}

    public function create(): View
    {
        return view('import.create', ['accountOptions' => $this->accountOptions(), 'batches' => $this->batches()->take(5)]);
    }

    /** Annule un import : ses opérations sont retirées (le relevé pourra être importé à nouveau). */
    public function undo(Request $request): RedirectResponse
    {
        $batch = $this->batches()->firstWhere('id', $request->integer('import'));
        if ($batch === null) {
            return redirect()->route('import.create')->withErrors(['undo' => 'Cet import n\'existe plus.']);
        }
        DB::transaction(function () use ($batch) {
            foreach (MoneyTransaction::query()->whereIn('id', $batch['ids'])->get() as $transaction) {
                // Virement entre deux comptes : l'autre ligne redevient une opération ordinaire.
                if ($transaction->transfer_key !== null) {
                    MoneyTransaction::query()->where('transfer_key', $transaction->transfer_key)->whereNotIn('id', $batch['ids'])->get()
                        ->each(fn (MoneyTransaction $peer) => $peer->update(['transfer_key' => null, 'kind' => MoneyTransaction::kindFor($peer->amount)]));
                }
                $transaction->delete();
            }
            // Solde de départ calé pendant cet import : remis comme avant.
            $before = (array) app(Settings::class)->get('imports.openings', []);
            if ($opening = $before[$batch['id']] ?? null) {
                $account = MoneyAccount::query()->find($batch['account_id']);
                if ($account && $account->opening_balance === $opening['set']) {
                    $account->update(['opening_balance' => $opening['balance'], 'opening_on' => $opening['on']]);
                }
                app(Settings::class)->set(['imports.openings' => array_diff_key($before, [$batch['id'] => 1])]);
            }
        });
        app(MoneyAlertService::class)->check();
        ActivityLogger::log('argent.import', 'Import annulé dans l\'app Argent ('.count($batch['ids']).' opération(s))');

        return redirect()->route('import.create', ['compte' => $batch['account_id']])
            ->with('status', 'Import annulé : '.count($batch['ids']).' opération'.(count($batch['ids']) > 1 ? 's retirées' : ' retirée').'.');
    }

    /**
     * Les imports des 60 derniers jours, le plus récent d'abord : opérations d'un même compte
     * enregistrées en même temps.
     *
     * @return Collection<int, array{id: int, ids: list<int>, account_id: int, account: string, at: Carbon, in: int, out: int}>
     */
    private function batches(): Collection
    {
        $batches = [];
        $rows = MoneyTransaction::query()->where('source', 'import')->where('created_at', '>=', now()->subDays(60))
            ->orderBy('id')->get(['id', 'account_id', 'amount', 'created_at']);
        foreach ($rows as $row) {
            $last = array_key_last($batches);
            if ($last === null || $batches[$last]['account_id'] !== $row->account_id || abs($batches[$last]['at']->diffInSeconds($row->created_at)) > 5) {
                $batches[] = ['id' => $row->id, 'ids' => [], 'account_id' => $row->account_id, 'at' => $row->created_at, 'in' => 0, 'out' => 0];
                $last = array_key_last($batches);
            }
            $batches[$last]['ids'][] = $row->id;
            $batches[$last]['at'] = $row->created_at;
            $batches[$last][$row->amount > 0 ? 'in' : 'out'] += $row->amount;
        }
        $names = MoneyAccount::query()->pluck('name', 'id');

        return collect($batches)->reverse()->values()->map(fn ($batch) => $batch + ['account' => $names[$batch['account_id']] ?? '']);
    }

    public function preview(Request $request): RedirectResponse
    {
        // Un ou plusieurs relevés d'un coup (CSV, OFX ou PDF).
        $files = array_values(array_filter(array_merge(
            $request->hasFile('files') ? (array) $request->file('files') : [],
            $request->hasFile('file') ? [$request->file('file')] : [],
        )));
        $request->merge(['files_count' => count($files)]);
        $request->validate([
            'account_id' => ['required', 'integer', Rule::exists('money_accounts', 'id')],
            'files_count' => ['integer', 'min:1', 'max:24'],
            'files.*' => ['file', 'max:8192', $this->statementFile(...)],
            'file' => ['nullable', 'file', 'max:8192', $this->statementFile(...)],
            'pdf_password' => ['nullable', 'string', 'max:100'],
        ], [
            'files_count.min' => 'Choisissez le fichier du relevé.',
            'files_count.max' => '24 fichiers au plus à la fois.',
            'files.*.max' => 'Fichier trop lourd (8 Mo au plus).',
        ], ['account_id' => 'compte']);

        // Plusieurs relevés qui se recouvrent : une opération n'est gardée qu'une fois
        // (autant de fois qu'elle apparaît dans un même fichier, pas la somme des fichiers).
        $account = MoneyAccount::query()->findOrFail((int) $request->input('account_id'));
        $rows = [];
        $kept = [];
        $unread = [];
        $reports = [];
        $checks = [];
        foreach ($files as $number => $file) {
            $parsed = $this->importer->parse((string) file_get_contents($file->getRealPath()), (string) $request->input('pdf_password', ''));
            if ($parsed === []) {
                $issue = $this->importer->pdfIssue ?? 'empty';
                $unread[] = $file->getClientOriginalName().' ('.self::ISSUES[$issue].')';
                $reports[] = self::report($number + 1, $issue, $this->importer->pdfReport);
            }
            if ($parsed !== [] && $this->importer->pdfCheck !== null) {
                $checks[] = ['name' => $file->getClientOriginalName()] + $this->importer->pdfCheck;
            }
            $counts = [];
            foreach ($parsed as $row) {
                $hash = $this->importer->hash($account, $row);
                $counts[$hash] = ($counts[$hash] ?? 0) + 1;
                if ($counts[$hash] > ($kept[$hash] ?? 0)) {
                    $kept[$hash] = $counts[$hash];
                    $rows[] = $row;
                }
            }
        }
        if ($rows === []) {
            $issues = array_unique(array_column($reports, 'issue'));
            $request->session()->flash('import_report', implode("\n\n", array_column($reports, 'text')));
            $request->session()->flash('import_issue', $issues[0] ?? 'empty');
            throw ValidationException::withMessages(['file' => implode(' ', array_map(fn ($issue) => self::HELP[$issue], $issues ?: ['empty']))]);
        }
        // Plusieurs relevés : remis dans l'ordre des dates (un seul : l'ordre du fichier).
        if (count($files) > 1) {
            usort($rows, fn ($a, $b) => strcmp($a['date'], $b['date']));
        }
        $rows = array_slice($rows, 0, MoneyImportService::MAX_ROWS);

        $this->forget($request);
        $path = self::FOLDER.'/'.Str::random(32).'.json';
        Storage::disk('local')->put($path, json_encode(['account_id' => $account->id, 'rows' => $rows, 'unread' => $unread, 'checks' => $checks]));
        $request->session()->put(self::SESSION_KEY, $path);

        return redirect()->route('import.show');
    }

    /** Pourquoi un fichier n'a rien donné (en bref, dans la liste des fichiers). */
    private const ISSUES = [
        'password' => 'demande un mot de passe',
        'unreadable' => 'fichier abîmé',
        'no_text' => 'image sans texte',
        'layout' => 'lignes non reconnues',
        'columns' => 'colonnes non reconnues',
        'empty' => 'aucune opération trouvée',
    ];

    /** Que faire, selon le problème. */
    private const HELP = [
        'password' => 'Ce relevé demande un mot de passe pour s\'ouvrir : tapez-le dans « Le PDF demande un mot de passe ? » (il ne sert qu\'à le lire, il n\'est pas gardé).',
        'unreadable' => 'Ce fichier PDF n\'a pas pu être ouvert (abîmé, ou pas vraiment un PDF). Téléchargez-le à nouveau depuis l\'app ou le site de la banque.',
        'no_text' => 'Ce PDF ne contient qu\'une image (scan, photo ou capture d\'écran) : il n\'y a aucun texte à lire. Prenez le relevé PDF de la banque (dans son app ou sur son site, rubrique Relevés / Documents), ou l\'export CSV des opérations.',
        'layout' => 'Le texte du relevé est bien lu, mais ses lignes d\'opérations ne sont pas reconnues. Copiez les « détails techniques » ci-dessous (ni montant ni libellé dedans) et envoyez-les pour que ce format soit ajouté. En attendant : export CSV des opérations depuis le site de la banque.',
        'columns' => 'Ce fichier a bien été ouvert, mais je n\'y trouve pas d\'opérations (une date et un montant par ligne). Vérifiez que c\'est bien la liste des opérations du compte. Si oui, copiez les « détails techniques » ci-dessous (ni montant ni libellé dedans) et envoyez-les pour que ce format soit ajouté.',
        'empty' => 'Aucune opération reconnue. Prenez le relevé PDF de la banque (pas une photo ou un scan), ou exportez les opérations en CSV (ou OFX) depuis l\'espace en ligne de la banque.',
    ];

    /**
     * Détails d'un fichier non lu, sans montant ni libellé : de quoi comprendre un format de relevé.
     *
     * @param  array<string, mixed>  $seen
     * @return array{issue: string, text: string}
     */
    private static function report(int $number, string $issue, array $seen): array
    {
        if (isset($seen['delimiter'])) {
            return ['issue' => $issue, 'text' => implode("\n", [
                'Fichier '.$number.' (CSV) : '.$issue,
                'Séparateur : '.($seen['delimiter'] === "\t" ? 'tabulation' : $seen['delimiter']),
                'Allure des lignes :', ...($seen['shapes'] ?? []),
            ])];
        }
        $lines = [
            'Fichier '.$number.' : '.$issue,
            'Protection : '.($seen['protection'] ?? 'aucune'),
            'Logiciel : '.($seen['producer'] ?? '?'),
            'Pages : '.($seen['pages'] ?? '?').' · morceaux de texte : '.($seen['pieces'] ?? '?').' · caractères : '.($seen['characters'] ?? '?')
                .' · lignes datées : '.($seen['dated_lines'] ?? '?').' · en-tête Débit/Crédit : '.(! empty($seen['header']) ? 'oui' : 'non'),
        ];
        if (! empty($seen['shapes'])) {
            $lines[] = 'Allure des lignes :';
            array_push($lines, ...$seen['shapes']);
        }

        return ['issue' => $issue, 'text' => implode("\n", $lines)];
    }

    public function show(Request $request): View|RedirectResponse
    {
        $data = $this->pending($request);
        if (! $data) {
            return redirect()->route('import.create');
        }
        $account = MoneyAccount::query()->findOrFail($data['account_id']);
        $rows = $this->importer->preview($account, $data['rows']);

        return view('import.show', [
            'account' => $account,
            'rows' => $rows,
            'counts' => collect($rows)->countBy('status'),
            'categoryOptions' => $this->categoryOptions(),
            'unread' => (array) ($data['unread'] ?? []),
            'checks' => collect($data['checks'] ?? []),
            'bank' => $this->bankBalance($account, $data),
            'guessed' => collect($rows)->contains('guessed', true),
            'tagNames' => MoneyTag::query()->whereNull('archived_at')->orderBy('name')->pluck('name'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->pending($request);
        if (! $data) {
            return redirect()->route('import.create')->withErrors(['file' => 'Aperçu expiré : choisissez à nouveau le fichier.']);
        }
        $account = MoneyAccount::query()->findOrFail($data['account_id']);
        $rows = $this->importer->preview($account, $data['rows']);
        $selected = array_map('intval', array_keys((array) $request->input('import', [])));
        $chosen = (array) $request->input('category', []);
        $scopes = (array) $request->input('scope', []);
        $flips = (array) $request->input('flip', []);
        $tags = (array) $request->input('tag', []);
        $categories = MoneyCategory::query()->pluck('type', 'id');

        $bank = $request->boolean('align') ? $this->bankBalance($account, $data) : null;

        $created = 0;
        $tagged = 0;
        $changes = [];
        $first = null;
        DB::transaction(function () use ($rows, $selected, $chosen, $scopes, $flips, $tags, $categories, $account, &$created, &$tagged, &$changes, &$first) {
            foreach ($selected as $index) {
                $row = $rows[$index] ?? null;
                if (! $row || $row['status'] === 'known') {
                    continue;
                }
                // Relevé PDF : le sens (entrée / sortie) deviné peut être inversé dans l'aperçu.
                if (! empty($row['guessed']) && ! empty($flips[$index])) {
                    $row['amount'] = -$row['amount'];
                }
                // Perso ou pro : gardé sur l'opération (toujours pour un compte mixte, sinon s'il diffère du compte).
                $scope = in_array($scopes[$index] ?? null, ['perso', 'pro'], true) ? $scopes[$index] : $row['scope'];
                $explicit = $account->mixed || $scope !== $account->scope;
                $categoryId = (int) ($chosen[$index] ?? 0) ?: null;
                // Catégorie de revenu sur une dépense (ou l'inverse) : ignorée.
                if ($categoryId && ($categories[$categoryId] ?? null) !== MoneyTransaction::kindFor($row['amount'])) {
                    $categoryId = null;
                }
                $transaction = MoneyTransaction::query()->create([
                    'account_id' => $account->id,
                    'occurred_on' => $row['date'],
                    'amount' => $row['amount'],
                    'kind' => MoneyTransaction::kindFor($row['amount']),
                    'category_id' => $categoryId,
                    'label' => $row['label'],
                    'source' => 'import',
                    'import_hash' => $row['hash'],
                    'recurring_id' => $row['status'] === 'price' ? $row['recurring_id'] : null,
                    'scope' => $explicit ? $scope : null,
                ]);
                $first ??= $transaction->id;
                if ($explicit) {
                    $this->importer->learnScope($row['label'], $scope);
                }
                // Chantier ou projet (créé s'il n'existe pas encore).
                $tagIds = is_string($tags[$index] ?? null) ? MoneyTag::idsFromInput(mb_substr($tags[$index], 0, 300)) : [];
                if ($tagIds !== []) {
                    $transaction->tags()->sync($tagIds);
                    $tagged++;
                }
                // Abonnement à un autre prix : il remplace le prélèvement prévu, et la dépense fixe prend le nouveau prix.
                if ($row['status'] === 'price') {
                    MoneyTransaction::query()->whereKey($row['replaces'])->where('source', 'recurring')->first()?->delete();
                    $recurring = MoneyRecurring::query()->find($row['recurring_id']);
                    if ($recurring && $recurring->amount !== $row['amount']) {
                        $changes[] = ['id' => $recurring->id, 'label' => $recurring->label, 'old' => $recurring->amount, 'new' => $row['amount'], 'on' => today()->toDateString()];
                        $recurring->update(['amount' => $row['amount']]);
                    }
                }
                if ($categoryId && $categoryId !== $row['category_id']) {
                    $this->importer->learn($row['label'], $categoryId);
                }
                $created++;
            }
        });
        // Solde de l'app calé sur celui de la banque, si demandé.
        $aligned = $bank !== null && ($bank['start'] || $account->balance($bank['on']) !== $bank['amount']);
        $opening = ['balance' => $account->opening_balance, 'on' => $account->opening_on->toDateString()];
        if ($aligned && $bank['start']) {
            // Compte tout neuf : son solde part de celui du relevé.
            $account->update(['opening_balance' => $bank['amount'], 'opening_on' => $bank['on']->copy()->addDay()]);
        } elseif ($aligned) {
            $account->update(['opening_balance' => $account->opening_balance + $bank['amount'] - $account->balance($bank['on'])]);
        }
        if ($aligned && $first !== null) {
            $settings = app(Settings::class);
            $settings->set(['imports.openings' => array_slice([$first => $opening + ['set' => $account->opening_balance]] + (array) $settings->get('imports.openings', []), 0, 10, true)]);
        }
        $this->forget($request);
        if ($changes !== []) {
            $settings = app(Settings::class);
            $settings->set(['subscriptions.price_changes' => array_slice([...(array) $settings->get('subscriptions.price_changes', []), ...$changes], -20)]);
        }
        app(MoneyAlertService::class)->check();
        ActivityLogger::log('argent.import', 'Relevé importé dans l\'app Argent ('.$created.' opération(s))');

        return redirect()->route('transactions.index', ['compte' => $account->id, 'periode' => 'tout'])
            ->with('status', $created.' opération'.($created > 1 ? 's importées' : ' importée').'.'
                .($aligned ? ' Solde du compte calé sur celui de la banque.' : '')
                .($tagged ? ' '.$tagged.' mise'.($tagged > 1 ? 's' : '').' sur un chantier.' : '')
                .($changes ? ' Nouveau prix pour '.implode(', ', array_map(fn ($c) => '« '.$c['label'].' »', $changes)).' : les Fixes sont à jour.' : ''));
    }

    /** PDF (même mal étiqueté par l'app de la banque), CSV, OFX ; une photo est expliquée. */
    private function statementFile(string $attribute, mixed $file, \Closure $fail): void
    {
        if (! $file instanceof UploadedFile || in_array($file->guessExtension(), ['csv', 'txt', 'ofx', 'qfx', 'xml', 'pdf'], true)
            || str_contains((string) file_get_contents($file->getRealPath(), false, null, 0, 1024), '%PDF-')) {
            return;
        }
        $fail(str_starts_with((string) $file->getMimeType(), 'image/')
            ? 'C\'est une photo : je ne peux lire que le relevé PDF de la banque (dans son app ou sur son site, rubrique Relevés / Documents).'
            : 'Les relevés doivent être en PDF, CSV (export Excel de la banque) ou OFX.');
    }

    /**
     * Solde écrit sur le relevé contrôlé le plus récent, s'il peut être comparé à celui de l'app.
     *
     * Un compte tout neuf (sans solde ni opération) part du solde de ce relevé (« start »).
     *
     * @return array{amount: int, on: Carbon, start: bool}|null
     */
    private function bankBalance(MoneyAccount $account, array $data): ?array
    {
        $latest = collect($data['checks'] ?? [])->where('status', 'ok')->whereNotNull('close_on')->sortBy('close_on')->last();
        if (! $latest || $account->isDebt() || $latest['close_on'] > today()->toDateString()) {
            return null;
        }
        $before = $latest['close_on'] < $account->opening_on->toDateString();
        if ($before && ($account->opening_balance !== 0 || $account->transactions()->exists())) {
            return null;
        }

        return ['amount' => (int) $latest['close'], 'on' => Carbon::parse($latest['close_on']), 'start' => $before];
    }

    /** @return array{account_id: int, rows: list<array{date: string, label: string, amount: int, fitid: ?string}>}|null */
    private function pending(Request $request): ?array
    {
        $path = (string) $request->session()->get(self::SESSION_KEY, '');
        if ($path === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $data = json_decode((string) Storage::disk('local')->get($path), true);

        return is_array($data) && isset($data['account_id'], $data['rows']) ? $data : null;
    }

    private function forget(Request $request): void
    {
        $path = (string) $request->session()->pull(self::SESSION_KEY, '');
        if ($path !== '') {
            Storage::disk('local')->delete($path);
        }
    }
}
