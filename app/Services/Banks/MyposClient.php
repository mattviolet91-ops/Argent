<?php

namespace App\Services\Banks;

use App\Models\MoneyBankLink;
use App\Support\CsvStatement;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * myPOS (API Gateway) : une intégration « Account management » du Portail des partenaires,
 * approuvée par le compte marchand. Deux passes par mise à jour : le jeton de l'intégration
 * (une heure), puis la session du compte marchand (quelques minutes). myPOS ne donne pas le
 * solde : il est noté une fois à la liaison, puis suivi avec chaque opération.
 * https://developers.mypos.com/apis/identity
 */
class MyposClient extends BankClient
{
    private const URL = 'https://api-gateway.mypos.com/';

    /** @var array<string, array{value: string, until: Carbon}> jeton et session, en mémoire seulement */
    private array $passes = [];

    public function key(): string
    {
        return 'mypos';
    }

    public function name(): string
    {
        return 'myPOS';
    }

    public function fields(): array
    {
        return [
            'partner_id' => ['label' => 'Partner ID', 'secret' => false, 'prefix' => 'mps-p-', 'group' => 'Votre intégration (onglet Summary)'],
            'application_id' => ['label' => 'Application ID', 'secret' => false, 'prefix' => 'mps-app-'],
            'client_id' => ['label' => 'Partner Client ID', 'secret' => false, 'prefix' => 'client_'],
            'client_secret' => ['label' => 'Partner Secret', 'secret' => true, 'prefix' => 'secret_'],
            'merchant_id' => ['label' => 'Merchant Client ID', 'secret' => false, 'prefix' => 'cli_', 'group' => 'Votre compte marchand (onglet Merchants)'],
            'merchant_secret' => ['label' => 'Merchant Client Secret', 'secret' => true, 'prefix' => 'sec_'],
        ];
    }

    public function givesBalance(): bool
    {
        return false;
    }

    /** Trois refus de suite et myPOS bloque l'accès : une clé refusée n'est réessayée que si on la renvoie. */
    public function locksOut(): bool
    {
        return true;
    }

    public function configure(array $values): void
    {
        $this->passes = [];
        // Clés de l'ancienne API de myPOS, remplacée par l'API Gateway.
        $this->settings->forget([$this->setting('login'), $this->setting('secret')]);
        parent::configure($values);
    }

    public function accounts(): array
    {
        $json = $this->call('accounts', ['page' => 1, 'size' => self::PAGE]);

        return collect($this->items('accounts', $json))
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
        $from = ($changedSince && $changedSince->gt($link->since) ? $changedSince : $link->since)->toDateString().'T00:00:00Z';
        $operations = [];
        $previous = null;
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $json = $this->call('transactions', ['account_number' => $link->external_id, 'from_date' => $from, 'page' => $page, 'size' => self::PAGE]);
            $rows = $this->items('transactions', $json);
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
            if (empty($json['has_next_page'])) {
                break;
            }
            $previous = $rows;
        }

        return array_values($operations);
    }

    /** @return array{ref: string, date: string, amount: int, label: string, notes: ?string, gone: bool, cash: bool}|null */
    private function operation(array $t, MoneyBankLink $link): ?array
    {
        if (isset($t['account_number']) && (string) $t['account_number'] !== $link->external_id) {
            return null;
        }
        $amount = self::cents($t['transaction_amount'] ?? null);
        $on = (string) ($t['date'] ?? '');
        $sign = ['credit' => 1, 'debit' => -1][strtolower((string) ($t['sign'] ?? ''))] ?? null;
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

    /** Lignes d'une page (« items » vaut parfois null quand il n'y a rien). */
    private function items(string $what, array $json): array
    {
        $items = array_key_exists('items', $json) ? $json['items'] ?? [] : null;

        return is_array($items) ? array_values($items) : throw $this->unexpected($what, $json);
    }

    /** @return array<array-key, mixed> */
    private function call(string $path, array $query, bool $again = false): array
    {
        $token = $this->token();
        $session = $this->session($token);
        $status = null;
        try {
            return $this->read($path, function () use ($token, $session, $path, $query, &$status) {
                $response = $this->http()->withToken($token)->withHeaders([
                    'X-Session' => $session,
                    'X-Partner-Id' => $this->stored('partner_id'),
                    'X-Application-Id' => $this->stored('application_id'),
                ])->get(self::URL.'accounting/v1/'.$path, $query);
                $status = $response->status();

                return $response;
            });
        } catch (BankException $e) {
            // Session finie en route : une nouvelle, une seule fois.
            if ($status === 401 && ! $again) {
                $this->passes = [];

                return $this->call($path, $query, true);
            }
            throw $e->refused ? new BankException('myPOS accepte vos clés mais refuse l\'accès aux comptes : vérifiez le Partner ID et l\'Application ID, et que votre intégration est bien de type « Account management ».', true, $e->detail, 'application_id') : $e;
        }
    }

    /** Jeton de l'intégration : premier des deux passes. */
    private function token(): string
    {
        return $this->pass('token', 'access_token', fn () => $this->http()->asForm()->post(self::URL.'api/v1/oauth/token', [
            'client_id' => $this->stored('client_id'), 'client_secret' => $this->stored('client_secret'), 'grant_type' => 'client_credentials',
        ]), 'myPOS refuse les clés de votre intégration : vérifiez le Partner Client ID et le Partner Secret (onglet Summary).', 'client_secret');
    }

    /** Session du compte marchand, ouverte avec le jeton. */
    private function session(string $token): string
    {
        return $this->pass('session', 'session', fn () => $this->http()->withToken($token)->asJson()->post(self::URL.'api/v1/auth/session', [
            'client_id' => $this->stored('merchant_id'), 'client_secret' => $this->stored('merchant_secret'),
        ]), 'myPOS refuse les clés de votre compte marchand : vérifiez le Merchant Client ID et le Merchant Client Secret (onglet Merchants). Attention : après 3 refus de suite, myPOS bloque l\'accès.', 'merchant_secret');
    }

    /**
     * Demande un passe, gardé jusqu'à un peu avant sa fin et jamais enregistré.
     *
     * @param  callable(): Response  $send
     */
    private function pass(string $what, string $name, callable $send, string $refusal, string $field): string
    {
        if (isset($this->passes[$what]) && now()->lt($this->passes[$what]['until'])) {
            return $this->passes[$what]['value'];
        }
        try {
            $response = $send();
        } catch (Throwable) {
            throw new BankException('myPOS ne répond pas pour le moment : l\'app réessaiera toute seule.', detail: $what.' : pas de réponse');
        }
        $json = $response->json();
        // Mauvais identifiants (400, 401, 403) ou accès bloqué (423).
        if (in_array($response->status(), [400, 401, 403, 423], true)) {
            throw new BankException($refusal, true, $this->detail($what, $response, $json), $field);
        }
        $value = $this->read($what, fn () => $response)[$name] ?? null;
        if (! is_string($value) || $value === '') {
            throw $this->unexpected($what, $json);
        }
        $this->passes[$what] = ['value' => $value, 'until' => now()->addSeconds(max(0, (int) ($json['expires_in'] ?? 300) - 30))];

        return $value;
    }
}
