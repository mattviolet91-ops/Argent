<?php

namespace App\Services;

use App\Models\MoneyAccount;
use App\Models\MoneyAttachment;
use App\Models\MoneyBankLink;
use App\Models\MoneyCategory;
use App\Models\MoneyRecurring;
use App\Models\MoneyTransaction;
use App\Services\Banks\BankClient;
use App\Services\Banks\BankException;
use App\Services\Banks\MyposClient;
use App\Services\Banks\QontoClient;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Banques en direct : les opérations de Qonto et de myPOS arrivent toutes seules sur le compte
 * choisi, jamais en double. Une opération déjà connue de l'app (relevé importé, dépense fixe,
 * paiement de l'app de devis, saisie à la main) est reconnue et gardée telle quelle ; les autres
 * sont ajoutées avec la catégorie apprise. Le solde du compte est calé sur celui de la banque.
 */
class BankSyncService
{
    /** Opérations revues à chaque mise à jour : une banque enregistre parfois avec retard. */
    private const OVERLAP_DAYS = 7;

    /** Écart de dates accepté pour reconnaître un mouvement déjà noté. */
    private const NEAR = 5;

    /** Paiement ou frais de l'app de devis : la date notée et celle de la banque s'écartent plus. */
    public const NEAR_QUOTES = 10;

    public function __construct(
        private readonly QontoClient $qonto,
        private readonly MyposClient $mypos,
        private readonly MoneyImportService $importer,
        private readonly MoneySyncService $quotes,
        private readonly MoneyOwnTransfers $transfers,
    ) {}

    /** @return array<string, BankClient> */
    public function clients(): array
    {
        return ['qonto' => $this->qonto, 'mypos' => $this->mypos];
    }

    /** Première erreur d'une banque reliée, à montrer sur le résumé (null : tout va bien). */
    public function firstError(): ?string
    {
        foreach ($this->clients() as $client) {
            if ($client->isConfigured() && $error = $client->error()) {
                return $error['message'];
            }
        }

        return null;
    }

    /** Compte des espèces : celui des réglages, sinon le seul compte « Espèces » de l'app. */
    public function cash(): ?MoneyAccount
    {
        if ($account = $this->quotes->cashAccount()) {
            return $account->archived_at ? null : $account;
        }
        $accounts = MoneyAccount::query()->active()->where('kind', 'especes')->limit(2)->get();

        return $accounts->count() === 1 ? $accounts[0] : null;
    }

    /**
     * Cherche les comptes ouverts chez cette banque.
     *
     * @return Collection<int, MoneyBankLink>
     *
     * @throws BankException
     */
    public function discover(string $provider): Collection
    {
        $accounts = $this->clients()[$provider]->accounts();
        foreach ($accounts as $account) {
            MoneyBankLink::query()->updateOrCreate(['provider' => $provider, 'external_id' => $account['id']], ['name' => $account['name'], 'iban_end' => $account['iban_end']]);
        }
        // Compte fermé, ou clé d'une autre entreprise : oublié s'il n'a jamais servi.
        MoneyBankLink::query()->where('provider', $provider)->whereNull('account_id')->whereNotIn('external_id', array_column($accounts, 'id'))
            ->whereDoesntHave('transactions')->get()->each->delete();

        return MoneyBankLink::query()->where('provider', $provider)->orderBy('id')->get();
    }

    /**
     * Relie un compte de banque à un compte de l'app, puis reprend ses opérations.
     *
     * @param  int|null  $balance  solde du jour, demandé seulement si la banque ne le donne pas
     * @return array{added: int, matched: int, removed: int}
     *
     * @throws BankException le compte reste relié : la mise à jour automatique réessaiera
     */
    public function connect(MoneyBankLink $link, MoneyAccount $account, Carbon $since, ?int $balance): array
    {
        DB::transaction(function () use ($link, $account, $since, $balance) {
            // Déjà relié à un autre compte dans le passé : ses opérations suivent.
            $link->transactions()->where('account_id', '!=', $account->id)->update(['account_id' => $account->id]);
            $link->update(['account_id' => $account->id, 'since' => $since->toDateString(), 'balance' => $balance, 'opening_before' => null, 'last_synced_at' => null]);
        });

        return $this->run($link->provider, manual: true)['totals'];
    }

    /**
     * Met à jour les comptes reliés.
     *
     * @param  bool  $manual  demandé par le propriétaire : nouveaux comptes cherchés, clé refusée réessayée, l'erreur remonte
     * @return array{totals: array{added: int, matched: int, removed: int}, accounts: int}
     *
     * @throws BankException seulement si $manual
     */
    public function run(?string $provider = null, bool $manual = false): array
    {
        $lock = Cache::lock('banks.sync', 300);
        try {
            $lock->block($manual ? 20 : 0);
        } catch (LockTimeoutException) {
            if ($manual) {
                throw new BankException('Une mise à jour est déjà en cours : revenez dans une minute.');
            }

            return ['totals' => ['added' => 0, 'matched' => 0, 'removed' => 0], 'accounts' => 0];
        }

        $totals = ['added' => 0, 'matched' => 0, 'removed' => 0];
        $accounts = 0;
        $failure = null;
        try {
            foreach ($this->clients() as $key => $client) {
                if (($provider !== null && $provider !== $key) || ! $client->isConfigured()) {
                    continue;
                }
                $error = $client->error();
                if (($error['refused'] ?? false) && (! $manual || $client->locksOut())) {
                    $failure ??= new BankException($error['message'], true, $error['detail']);

                    continue;
                }
                try {
                    if ($manual) {
                        // Compte ouvert, ou autre banque ajoutée dans Qonto, depuis la dernière fois.
                        $this->discover($key);
                    }
                    foreach (MoneyBankLink::query()->followed()->where('provider', $key)->with('account')->orderBy('id')->get() as $link) {
                        foreach ($this->sync($link, $client) as $name => $count) {
                            $totals[$name] += $count;
                        }
                        $accounts++;
                    }
                    $client->fail(null);
                } catch (BankException $e) {
                    $client->fail($e);
                    $failure ??= $e;
                }
            }
        } finally {
            $lock->release();
        }

        if (array_sum($totals) > 0) {
            // Virements entre ses comptes déjà reconnus une fois : reliés tout seuls ensuite.
            $this->transfers->confirmKnownRoutes();
            app(MoneyAlertService::class)->check();
        }
        if ($manual && $failure) {
            throw $failure;
        }

        return ['totals' => $totals, 'accounts' => $accounts];
    }

    /** @return array{added: int, matched: int, removed: int} */
    private function sync(MoneyBankLink $link, BankClient $client): array
    {
        // La banque d'abord (lent), la base ensuite (d'un bloc).
        $startedAt = now();
        $operations = $client->operations($link, $link->last_synced_at?->copy()->subDays(self::OVERLAP_DAYS));
        $balance = $client->givesBalance() ? (collect($client->accounts())->firstWhere('id', $link->external_id)['balance'] ?? null) : null;

        return DB::transaction(function () use ($link, $operations, $balance, $startedAt) {
            $account = $link->account;
            $first = $link->last_synced_at === null;
            if ($first) {
                $link->opening_before = ['balance' => $account->opening_balance, 'on' => $account->opening_on->toDateString()];
                if ($link->since->lt($account->opening_on)) {
                    $account->update(['opening_on' => $link->since]);
                }
            }

            [$fresh, $removed] = $this->refresh($link, $operations);
            $matched = $this->recognize($link, $account, $fresh);
            $new = array_values(array_diff_key($fresh, $matched));
            $this->add($link, $account, $new);

            // Banque qui ne donne pas son solde : celui noté à la liaison, plus chaque nouvelle opération.
            if ($balance === null && $link->balance !== null) {
                $balance = $link->balance + ($first ? 0 : array_sum(array_column($fresh, 'amount')));
            }
            $link->fill(['balance' => $balance, 'last_synced_at' => $startedAt])->save();
            $this->align($account, $balance);

            return ['added' => count($new), 'matched' => count($matched), 'removed' => $removed];
        });
    }

    /** Solde de l'app calé sur celui de la banque : le solde de départ absorbe l'écart. */
    private function align(MoneyAccount $account, ?int $balance): void
    {
        $gap = $balance === null ? 0 : $balance - $account->balance();
        if ($gap !== 0) {
            $account->update(['opening_balance' => $account->opening_balance + $gap]);
        }
    }

    /** Solde corrigé à la main (banque qui ne le donne pas). */
    public function setBalance(MoneyBankLink $link, int $balance): void
    {
        DB::transaction(function () use ($link, $balance) {
            $link->update(['balance' => $balance]);
            if ($link->account && $link->last_synced_at) {
                $this->align($link->account, $balance);
            }
        });
    }

    /**
     * Opérations déjà connues : montant définitif d'un paiement en cours, opération refusée retirée.
     * Retourne les nouvelles, par référence, et le nombre de retirées.
     *
     * @param  list<array{ref: string, date: string, amount: int, label: string, notes: ?string, gone: bool, cash: bool}>  $operations
     * @return array{0: array<string, array{ref: string, date: string, amount: int, label: string, notes: ?string, gone: bool, cash: bool}>, 1: int}
     */
    private function refresh(MoneyBankLink $link, array $operations): array
    {
        $known = collect(array_chunk(array_column($operations, 'ref'), 500))
            ->flatMap(fn ($refs) => MoneyTransaction::query()->whereIn('bank_ref', $refs)->get())->keyBy('bank_ref');
        $ignored = array_flip((array) $link->ignored);
        $since = $link->since->toDateString();
        $fresh = [];
        $removed = 0;
        foreach ($operations as $operation) {
            $transaction = $known->get($operation['ref']);
            if ($transaction && $operation['gone']) {
                $this->detach($transaction);
                $removed++;
            } elseif ($transaction && $transaction->amount !== $operation['amount'] && $transaction->source === 'banque') {
                $transaction->update(['amount' => $operation['amount']]);
                if ($peer = $this->peer($transaction)) {
                    $peer->update(['amount' => -$operation['amount']]);
                }
            } elseif (! $transaction && ! $operation['gone'] && $operation['amount'] !== 0 && $operation['date'] >= $since && ! isset($ignored[$operation['ref']])) {
                $fresh[$operation['ref']] = $operation;
            }
        }

        return [$fresh, $removed];
    }

    /**
     * Opérations que l'app connaît déjà d'ailleurs : même montant, à quelques jours. Le mouvement
     * garde son libellé, sa catégorie et son chantier ; il reçoit seulement la référence de la banque.
     *
     * @param  array<string, array{ref: string, date: string, amount: int}>  $fresh
     * @return array<string, true> références reconnues
     */
    private function recognize(MoneyBankLink $link, MoneyAccount $account, array $fresh): array
    {
        if ($fresh === []) {
            return [];
        }
        $dates = array_column($fresh, 'date');
        $between = fn ($q, int $days) => $q->whereDate('occurred_on', '>=', Carbon::parse(min($dates))->subDays($days))->whereDate('occurred_on', '<=', Carbon::parse(max($dates))->addDays($days));
        $cash = $this->cash();
        $candidates = MoneyTransaction::query()->whereNull('bank_ref')->where(fn ($q) => $q
            ->where(fn ($w) => $between($w->where('account_id', $account->id)->where('source', '!=', 'devis'), self::NEAR))
            // Payé ou réglé sur un autre compte que prévu : le mouvement des devis suit la banque.
            ->orWhere(fn ($w) => $between($w->where('source', 'devis')->when($cash && $cash->id !== $account->id, fn ($c) => $c->where('account_id', '!=', $cash->id)), self::NEAR_QUOTES)))
            ->get()->groupBy('amount')->map(fn ($group) => $group->keyBy('id'));

        $matched = [];
        // Même jour d'abord : deux achats du même prix gardent chacun leur date.
        foreach ([1, self::NEAR_QUOTES] as $limit) {
            foreach ($fresh as $ref => $operation) {
                $group = $candidates->get($operation['amount']);
                if (isset($matched[$ref]) || ! $group) {
                    continue;
                }
                $on = Carbon::parse($operation['date']);
                $gap = fn (MoneyTransaction $t) => (int) abs($t->occurred_on->diffInDays($on, false));
                $found = $group->filter(fn (MoneyTransaction $t) => $gap($t) <= min($limit, $t->source === 'devis' ? self::NEAR_QUOTES : self::NEAR))->sortBy($gap)->first();
                if ($found) {
                    $found->update(['bank_ref' => $ref, 'bank_link_id' => $link->id, 'account_id' => $account->id]);
                    $group->forget($found->id);
                    $matched[$ref] = true;
                }
            }
        }

        return $matched;
    }

    /**
     * Opérations nouvelles : catégorie et perso / pro appris, dépense fixe reconnue (même en avance
     * ou à un nouveau prix), retrait d'espèces versé au portefeuille.
     *
     * @param  list<array{ref: string, date: string, amount: int, label: string, notes: ?string, cash: bool}>  $operations
     */
    private function add(MoneyBankLink $link, MoneyAccount $account, array $operations): void
    {
        if ($operations === []) {
            return;
        }
        $guesses = $this->importer->preview($account, array_map(fn ($o) => ['date' => $o['date'], 'label' => $o['label'], 'amount' => $o['amount'], 'fitid' => null], $operations));
        $types = MoneyCategory::query()->pluck('type', 'id');
        $planned = MoneyRecurring::query()->where('active', true)->where(fn ($q) => $q->where('account_id', $account->id)->orWhere('to_account_id', $account->id))->get()->keyBy('id');
        $cash = $this->cash();
        $changes = [];
        foreach ($operations as $i => $operation) {
            $guess = $guesses[$i];
            $row = [
                'account_id' => $account->id, 'occurred_on' => $operation['date'], 'amount' => $operation['amount'], 'label' => $operation['label'],
                'notes' => $operation['notes'], 'source' => 'banque', 'bank_ref' => $operation['ref'], 'bank_link_id' => $link->id,
            ];
            if ($operation['cash'] && $cash && $cash->id !== $account->id) {
                $this->transfer($row, $cash);

                continue;
            }

            $recurring = null;
            if ($guess['status'] === 'price') {
                // Prélèvement prévu à l'ancien prix : remplacé par le vrai.
                $recurring = $planned->get($guess['recurring_id']);
                MoneyTransaction::query()->whereKey($guess['replaces'])->whereNull('bank_ref')->first()?->delete();
            } elseif ($recurring = $this->early($planned, $account, $operation)) {
                // Arrivé avant la date prévue : l'échéance est faite.
                $planned->forget($recurring->id);
                $recurring->update(['next_on' => $recurring->nextAfter($recurring->next_on)->toDateString()]);
                if ($recurring->isTransfer()) {
                    $other = $recurring->account_id === $account->id ? $recurring->toAccount : $recurring->account;
                    if ($other) {
                        $this->transfer($row + ['recurring_id' => $recurring->id], $other);

                        continue;
                    }
                }
            }
            if ($recurring && ! $recurring->isTransfer() && $change = $this->importer->newPrice($recurring, $operation['amount'])) {
                $changes[] = $change;
            }

            $kind = MoneyTransaction::kindFor($operation['amount']);
            $category = $recurring?->category_id ?? $guess['category_id'];
            // Perso ou pro : seulement ce qui a été appris ; sinon le compte décide (ou « À classer » s'il est mixte).
            $learned = $guess['scope_hint'] !== 'account' && ($account->mixed || $guess['scope'] !== $account->scope);
            MoneyTransaction::query()->create($row + [
                'kind' => $kind,
                'category_id' => $category && ($types[$category] ?? null) === $kind ? $category : null,
                'recurring_id' => $recurring?->id,
                'scope' => $learned ? $guess['scope'] : null,
            ]);
        }
        $this->importer->rememberPrices($changes);
    }

    /**
     * Dépense fixe ou virement automatique que la banque a passé un peu avant la date prévue.
     *
     * @param  Collection<int, MoneyRecurring>  $planned
     * @param  array{date: string, amount: int, label: string}  $operation
     */
    private function early(Collection $planned, MoneyAccount $account, array $operation): ?MoneyRecurring
    {
        $on = Carbon::parse($operation['date']);

        return $planned->first(function (MoneyRecurring $r) use ($account, $operation, $on) {
            $days = (int) $on->diffInDays($r->next_on, false);
            if ($days < -1 || $days > self::NEAR) {
                return false;
            }
            $amount = $r->isTransfer() ? ($r->account_id === $account->id ? -abs($r->amount) : abs($r->amount)) : $r->amount;
            if (! $r->isTransfer() && $r->account_id !== $account->id) {
                return false;
            }

            return ($amount === $operation['amount'] && $days <= 3) || (! $r->isTransfer() && $this->importer->isRecurring($operation['label'], $operation['amount'], $r));
        });
    }

    /**
     * Retrait d'espèces ou virement automatique : deux lignes liées, ni dépense ni revenu.
     *
     * @param  array<string, mixed>  $row
     */
    private function transfer(array $row, MoneyAccount $other): void
    {
        $link = ['kind' => 'transfer', 'transfer_key' => (string) Str::uuid()];
        MoneyTransaction::query()->create($row + $link);
        // L'autre côté déjà noté à la main (« 200 € mis dans le portefeuille ») : il est repris.
        $noted = MoneyTransaction::query()->real()->where('account_id', $other->id)->where('amount', -$row['amount'])->where('source', 'manual')->whereNull('claim')
            ->whereDate('occurred_on', '>=', Carbon::parse($row['occurred_on'])->subDays(self::NEAR))->whereDate('occurred_on', '<=', Carbon::parse($row['occurred_on'])->addDays(self::NEAR))->first();
        if ($noted) {
            $noted->update($link + ['category_id' => null, 'scope' => null]);

            return;
        }
        MoneyTransaction::query()->create([
            'account_id' => $other->id, 'occurred_on' => $row['occurred_on'], 'amount' => -$row['amount'],
            'label' => $row['label'], 'source' => 'banque', 'recurring_id' => $row['recurring_id'] ?? null,
        ] + $link);
    }

    private function peer(MoneyTransaction $transaction): ?MoneyTransaction
    {
        return $transaction->transfer_key
            ? MoneyTransaction::query()->where('transfer_key', $transaction->transfer_key)->whereKeyNot($transaction->id)->first()
            : null;
    }

    /** Retire une opération venue de la banque ; un mouvement noté ailleurs reste, sans sa référence. */
    private function detach(MoneyTransaction $transaction): void
    {
        if ($transaction->source !== 'banque') {
            $transaction->update(['bank_ref' => null, 'bank_link_id' => null]);

            return;
        }
        if ($peer = $this->peer($transaction)) {
            // L'autre côté créé avec elle s'en va aussi ; une vraie opération d'un autre compte redevient une entrée ou une sortie.
            $peer->source === 'banque' && $peer->bank_ref === null
                ? $this->erase([$peer->id])
                : $peer->update(['kind' => MoneyTransaction::kindFor($peer->amount), 'transfer_key' => null]);
        }
        $this->erase([$transaction->id]);
    }

    /** @param  list<int>  $ids */
    private function erase(array $ids): void
    {
        MoneyAttachment::purgeFor($ids);
        MoneyTransaction::query()->whereIn('id', $ids)->delete();
    }

    /**
     * Arrête de suivre un compte. $remove : retire aussi les opérations arrivées par ce lien et
     * remet le solde de départ d'avant.
     */
    public function unlink(MoneyBankLink $link, bool $remove): int
    {
        return DB::transaction(function () use ($link, $remove) {
            $count = 0;
            if ($remove) {
                foreach ($link->transactions()->get() as $transaction) {
                    $count += $transaction->source === 'banque' ? 1 : 0;
                    $this->detach($transaction);
                }
                if ($link->account && $link->opening_before) {
                    $link->account->update(['opening_balance' => (int) $link->opening_before['balance'], 'opening_on' => $link->opening_before['on']]);
                }
            }
            $link->update(['account_id' => null, 'since' => null, 'balance' => null, 'opening_before' => null, 'last_synced_at' => null] + ($remove ? ['ignored' => null] : []));

            return $count;
        });
    }

    /** Oublie les clés d'une banque et arrête de suivre ses comptes (leurs opérations restent). */
    public function forget(string $provider): void
    {
        foreach (MoneyBankLink::query()->where('provider', $provider)->get() as $link) {
            $this->unlink($link, false);
        }
        MoneyBankLink::query()->where('provider', $provider)->whereDoesntHave('transactions')->get()->each->delete();
        $this->clients()[$provider]->forget();
    }
}
