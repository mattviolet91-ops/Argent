<?php

namespace App\Services\Banks;

use App\Models\MoneyBankLink;
use App\Support\CsvStatement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * myPOS : identifiants API du commerçant (Client ID et Client Secret, créés dans son espace
 * myPOS). myPOS ne donne pas le solde : il est noté une fois à la liaison, puis suivi avec
 * chaque opération. https://developers.mypos.com
 */
class MyposClient extends BankClient
{
    private const AUTH = 'https://auth-api.mypos.com/oauth/token';

    private const URL = 'https://transactions-api.mypos.com/v1.1/';

    private ?string $token = null;

    public function key(): string
    {
        return 'mypos';
    }

    public function name(): string
    {
        return 'myPOS';
    }

    public function givesBalance(): bool
    {
        return false;
    }

    public function configure(string $login, string $secret): void
    {
        $this->token = null;
        parent::configure($login, $secret);
    }

    public function accounts(): array
    {
        $json = $this->call('accounts', ['page' => 1, 'size' => self::PAGE]);
        $accounts = $this->rows($json, ['items', 'accounts', 'data']) ?? throw $this->unexpected('accounts', $json);

        return collect($accounts)
            ->filter(fn ($a) => is_array($a) && ! empty($a['account_number']) && ($a['currency'] ?? 'EUR') === 'EUR'
                && empty($a['is_reserve']) && empty($a['is_suspense_account']))
            ->map(fn ($a) => [
                'id' => (string) $a['account_number'],
                'name' => mb_substr(trim((string) ($a['name'] ?? '')) ?: 'Compte myPOS', 0, 120),
                'iban_end' => self::ibanEnd(($a['iban'] ?? '') ?: $a['account_number']),
                'balance' => null,
            ])->values()->all();
    }

    public function operations(MoneyBankLink $link, ?Carbon $changedSince): array
    {
        $from = ($changedSince && $changedSince->gt($link->since) ? $changedSince : $link->since)->toDateString();
        $operations = [];
        $previous = null;
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $json = $this->call('transactions', ['account_number' => $link->external_id, 'from_date' => $from, 'page' => $page, 'size' => self::PAGE]);
            $rows = $this->rows($json, ['items', 'transactions', 'data']) ?? throw $this->unexpected('transactions', $json);
            // Page vide, ou la même encore une fois (numéro de page ignoré) : fin.
            if ($rows === [] || $rows === $previous) {
                break;
            }
            foreach ($rows as $row) {
                $operation = is_array($row) ? $this->operation($row, $link) : null;
                if ($operation) {
                    $operations[$operation['ref']] = $operation;
                }
            }
            if (! $this->hasNext($json, $page)) {
                break;
            }
            $previous = $rows;
        }

        return array_values($operations);
    }

    /** Une page de plus ? D'après la réponse ; si elle ne le dit pas, on demande la suivante. */
    private function hasNext(array $json, int $page): bool
    {
        if (isset($json['has_next_page'])) {
            return (bool) $json['has_next_page'];
        }
        $p = $json['pagination'] ?? null;

        return ! (is_array($p) && (int) ($p['size'] ?? 0) > 0 && isset($p['total'])) || $page * (int) $p['size'] < (int) $p['total'];
    }

    /** @return array{ref: string, date: string, amount: int, label: string, notes: ?string, gone: bool, cash: bool}|null */
    private function operation(array $t, MoneyBankLink $link): ?array
    {
        if (isset($t['account_number']) && (string) $t['account_number'] !== $link->external_id) {
            return null;
        }
        $amount = self::cents($t['transaction_amount'] ?? $t['amount'] ?? null);
        $on = (string) ($t['date'] ?? $t['transaction_date'] ?? '');
        $sign = match (strtoupper(substr((string) ($t['sign'] ?? ''), 0, 1))) {
            'C', '+' => 1,
            'D', '-' => -1,
            default => $amount !== null && $amount < 0 ? -1 : null,
        };
        if ($amount === null || $sign === null || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $on)) {
            throw $this->unexpected('transactions', [$t]);
        }
        $amount = $sign * abs($amount);
        $label = Str::squish((string) (($t['description'] ?? '') ?: ($t['billing_descriptor'] ?? '')));
        $label = CsvStatement::withoutAmount($label, $amount) ?: 'Opération myPOS';
        $type = (string) ($t['transaction_type'] ?? '');
        $payment = (string) ($t['payment_reference'] ?? '');

        return [
            // Un paiement et ses frais portent la même référence : le numéro interne les distingue.
            'ref' => 'mypos:'.(! empty($t['id']) ? $t['id'] : sha1(implode('|', [$payment, $type, $amount, $on, $payment === '' ? $label : '']))),
            'date' => substr($on, 0, 10),
            'amount' => $amount,
            'label' => mb_substr($label, 0, 160),
            'notes' => null,
            'gone' => false,
            'cash' => $amount < 0 && (bool) preg_match('/\b(atm|cash withdrawal|retrait|dab)\b/i', $label) && ! preg_match('/\b(fee|frais|commission)\b/i', $label),
        ];
    }

    /**
     * @param  list<string>  $names
     * @return list<mixed>|null
     */
    private function rows(array $json, array $names): ?array
    {
        if (array_is_list($json)) {
            return $json;
        }
        foreach ($names as $name) {
            if (is_array($json[$name] ?? null) && array_is_list($json[$name])) {
                return $json[$name];
            }
        }

        return null;
    }

    /** @return array<array-key, mixed> */
    private function call(string $path, array $query): array
    {
        $token = $this->token();

        return $this->read($path, fn () => $this->http()->withToken($token)
            ->withHeaders(['API-Key' => $this->stored('login'), 'X-Request-ID' => (string) Str::uuid()])
            ->get(self::URL.$path, $query));
    }

    /** Autorisation d'une heure, demandée à chaque mise à jour et jamais enregistrée. */
    private function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }
        try {
            $response = $this->http()->withBasicAuth($this->stored('login'), $this->stored('secret'))->asForm()
                ->post(self::AUTH, ['grant_type' => 'client_credentials']);
        } catch (\Throwable) {
            throw new BankException('myPOS ne répond pas pour le moment : l\'app réessaiera toute seule.', detail: 'token : pas de réponse');
        }
        $json = $response->json();
        // Mauvais identifiants : myPOS répond 400 ou 401 (« invalid_grant », « invalid_client »).
        if (in_array($response->status(), [400, 401, 403], true)) {
            throw $this->refused($this->detail('token', $response, $json));
        }
        $token = $this->read('token', fn () => $response)['access_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw $this->unexpected('token', $json);
        }

        return $this->token = $token;
    }
}
