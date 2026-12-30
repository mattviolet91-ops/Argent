<?php

namespace App\Services\Banks;

use App\Models\MoneyBankLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Qonto : clé API du propriétaire (Intégrations et partenariats → Clé API), un identifiant et
 * une clé secrète. Les comptes d'autres banques ajoutés dans Qonto (« Compte externe »)
 * arrivent aussi par elle. https://docs.qonto.com
 */
class QontoClient extends BankClient
{
    private const URL = 'https://thirdparty.qonto.com/v2/';

    public function key(): string
    {
        return 'qonto';
    }

    public function name(): string
    {
        return 'Qonto';
    }

    public function fields(): array
    {
        return [
            'login' => ['label' => 'Identifiant', 'secret' => false, 'placeholder' => 'ex. mon-entreprise-1234'],
            'secret' => ['label' => 'Clé secrète', 'secret' => true],
        ];
    }

    public function accounts(): array
    {
        $json = $this->call('organization?include_external_accounts=true', 'organization');
        $accounts = $json['organization']['bank_accounts'] ?? null;
        if (! is_array($accounts)) {
            throw $this->unexpected('organization', $json);
        }

        return collect($accounts)
            ->filter(fn ($a) => is_array($a) && ! empty($a['id']) && ($a['status'] ?? 'active') === 'active' && ($a['currency'] ?? 'EUR') === 'EUR')
            ->map(fn ($a) => [
                'id' => (string) $a['id'],
                'name' => mb_substr(trim((string) ($a['name'] ?? '')) ?: (empty($a['is_external_account']) ? 'Compte Qonto' : 'Autre banque'), 0, 60)
                    .(empty($a['is_external_account']) ? '' : ' (via Qonto)'),
                'iban_end' => self::ibanEnd($a['iban'] ?? null),
                // Solde disponible : les paiements par carte en cours y sont déjà déduits.
                'balance' => self::cents($a['authorized_balance'] ?? $a['balance'] ?? null),
            ])->values()->all();
    }

    public function operations(MoneyBankLink $link, ?Carbon $changedSince): array
    {
        $query = 'bank_account_id='.rawurlencode($link->external_id).'&status[]=completed&status[]=pending&per_page='.self::PAGE
            .($changedSince
                ? '&status[]=declined&status[]=reversed&sort_by=updated_at:asc&updated_at_from='.rawurlencode($changedSince->copy()->utc()->toIso8601ZuluString())
                : '&sort_by=emitted_at:asc&emitted_at_from='.rawurlencode($link->since->copy()->startOfDay()->utc()->toIso8601ZuluString()));

        $operations = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $json = $this->call('transactions?'.$query.'&page='.$page, 'transactions');
            if (! is_array($json['transactions'] ?? null)) {
                throw $this->unexpected('transactions', $json);
            }
            foreach ($json['transactions'] as $t) {
                $operation = is_array($t) ? $this->operation($t) : null;
                if ($operation) {
                    $operations[$operation['ref']] = $operation;
                }
            }
            if (empty($json['meta']['next_page']) || $json['transactions'] === []) {
                break;
            }
        }

        return array_values($operations);
    }

    /** @return array{ref: string, date: string, amount: int, label: string, notes: ?string, gone: bool, cash: bool}|null */
    private function operation(array $t): ?array
    {
        $amount = self::cents($t['amount'] ?? null);
        $on = $t['emitted_at'] ?? $t['settled_at'] ?? null;
        if (empty($t['id']) || $amount === null || ! $on || ! in_array($t['side'] ?? null, ['credit', 'debit'], true)) {
            throw $this->unexpected('transactions', [$t]);
        }
        $credit = $t['side'] === 'credit';
        $status = $t['status'] ?? 'completed';
        // Argent annoncé mais pas encore arrivé : attendu, pas encore compté.
        if ($credit && $status === 'pending') {
            return null;
        }
        $reference = Str::squish((string) ($t['reference'] ?? ''));
        $label = Str::squish((string) (($t['label'] ?? '') ?: ($t['clean_counterparty_name'] ?? ''))) ?: 'Opération Qonto';
        if ($reference !== '' && ! str_contains(mb_strtolower($label), mb_strtolower($reference))) {
            $label .= ' · '.$reference;
        }

        return [
            'ref' => 'qonto:'.$t['id'],
            // Heure de la banque en temps universel : un achat de 0 h 30 est bien du jour même.
            'date' => Carbon::parse($on)->timezone(config('app.timezone'))->toDateString(),
            'amount' => $credit ? abs($amount) : -abs($amount),
            'label' => mb_substr($label, 0, 160),
            'notes' => mb_substr(trim((string) ($t['note'] ?? '')), 0, 500) ?: null,
            'gone' => ! in_array($status, ['completed', 'pending'], true),
            'cash' => ! $credit && ($t['category'] ?? '') === 'atm' && ($t['operation_type'] ?? '') !== 'qonto_fee',
        ];
    }

    /** @return array<array-key, mixed> */
    private function call(string $path, ?string $what = null): array
    {
        return $this->read($what ?? $path, fn () => $this->http()
            ->withHeaders(['Authorization' => $this->stored('login').':'.$this->stored('secret')])
            ->get(self::URL.$path));
    }
}
