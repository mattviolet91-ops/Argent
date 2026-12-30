<?php

namespace App\Services\Banks;

use App\Models\MoneyBankLink;
use App\Services\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Une banque reliée avec ses propres clés d'accès, tapées par le propriétaire dans l'app et
 * gardées chiffrées. L'app ne fait que lire : aucun appel ne paie, ne vire ou ne modifie.
 */
abstract class BankClient
{
    /** Opérations demandées par page. */
    protected const PAGE = 100;

    /** Garde-fou : jamais plus de pages en une fois (10 000 opérations). */
    protected const MAX_PAGES = 100;

    public function __construct(protected readonly Settings $settings) {}

    /** Nom court : réglages, références des opérations, adresses des pages. */
    abstract public function key(): string;

    abstract public function name(): string;

    /**
     * Ce que le propriétaire recopie depuis sa banque. « prefix » : début habituel de la valeur, pour
     * repérer deux champs échangés ; « group » : titre placé au-dessus du champ.
     *
     * @return array<string, array{label: string, secret: bool, prefix?: string, placeholder?: string, group?: string}>
     */
    abstract public function fields(): array;

    /**
     * Comptes en euros ouverts chez cette banque. « balance » : solde du jour, null si la banque ne le donne pas.
     *
     * @return list<array{id: string, name: string, iban_end: ?string, balance: ?int}>
     *
     * @throws BankException
     */
    abstract public function accounts(): array;

    /**
     * Opérations d'un compte : tout depuis $link->since si $changedSince est null, sinon ce qui a
     * bougé depuis. « gone » : opération refusée ou annulée ; « cash » : retrait d'espèces.
     *
     * @return list<array{ref: string, date: string, amount: int, label: string, notes: ?string, gone: bool, cash: bool}>
     *
     * @throws BankException
     */
    abstract public function operations(MoneyBankLink $link, ?Carbon $changedSince): array;

    /** La banque donne-t-elle le solde du compte ? Sinon il est demandé une fois, à la liaison. */
    public function givesBalance(): bool
    {
        return true;
    }

    /** La banque bloque-t-elle l'accès après quelques refus ? Alors aucun nouvel essai sans que les clés soient renvoyées. */
    public function locksOut(): bool
    {
        return false;
    }

    public function isConfigured(): bool
    {
        return collect($this->fields())->keys()->every(fn ($name) => $this->has($name));
    }

    /** Cette valeur est-elle déjà enregistrée ? */
    public function has(string $name): bool
    {
        return $this->stored($name) !== '';
    }

    /** @param  array<string, string>  $values  valeurs tapées ; celles qui manquent restent comme avant */
    public function configure(array $values): void
    {
        $this->settings->set(collect($values)->only(array_keys($this->fields()))
            ->mapWithKeys(fn ($value, $name) => [$this->setting($name) => Crypt::encryptString($value)])->all());
        $this->fail(null);
    }

    public function forget(): void
    {
        $this->settings->forget([$this->setting('')]);
    }

    /** Retient l'erreur de la dernière mise à jour (null : tout va bien). */
    public function fail(?BankException $error): void
    {
        if ($error === null && $this->error() === null) {
            return;
        }
        $this->settings->set([$this->setting('error') => $error
            ? ['message' => $error->getMessage(), 'refused' => $error->refused, 'detail' => $error->detail, 'at' => now()->toIso8601String()]
            : null]);
    }

    /** @return array{message: string, refused: bool, detail: string, at: string}|null */
    public function error(): ?array
    {
        $error = $this->settings->get($this->setting('error'));

        return is_array($error) && isset($error['message']) ? $error + ['refused' => false, 'detail' => '', 'at' => ''] : null;
    }

    protected function setting(string $name): string
    {
        return 'banks.'.$this->key().'.'.$name;
    }

    /** Identifiant ou clé, déchiffré (vide : pas réglé). */
    protected function stored(string $name): string
    {
        $encrypted = (string) $this->settings->get($this->setting($name), '');
        try {
            return $encrypted === '' ? '' : Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return '';
        }
    }

    /** Requête prête : JSON, délais courts, une seconde chance si la banque est occupée (jamais si la clé est refusée). */
    protected function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(10)->timeout(25)->retry(2, 1500, fn (Throwable $e) => $e instanceof ConnectionException
            || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)), throw: false);
    }

    /**
     * Envoie la requête et rend le JSON, ou explique ce qui ne va pas.
     *
     * @param  callable(): Response  $send
     * @return array<array-key, mixed>
     *
     * @throws BankException
     */
    protected function read(string $what, callable $send): array
    {
        try {
            $response = $send();
        } catch (Throwable) {
            throw new BankException($this->name().' ne répond pas pour le moment : l\'app réessaiera toute seule.', detail: $what.' : pas de réponse');
        }
        $json = $response->json();
        if (in_array($response->status(), [401, 403], true)) {
            throw $this->refused($this->detail($what, $response, $json));
        }
        if (! $response->successful() || ! is_array($json)) {
            throw new BankException($response->status() === 429 || $response->serverError()
                ? $this->name().' est occupé (erreur '.$response->status().') : l\'app réessaiera toute seule.'
                : $this->name().' a répondu autre chose que prévu (erreur '.$response->status().').', detail: $this->detail($what, $response, $json));
        }

        return $json;
    }

    protected function refused(string $detail): BankException
    {
        return new BankException('Clé refusée par '.$this->name().' : vérifiez l\'identifiant et la clé secrète, ou créez-en une nouvelle.', true, $detail);
    }

    /** Réponse lisible mais pas dans la forme attendue : seuls les noms des champs sont gardés. */
    protected function unexpected(string $what, mixed $json): BankException
    {
        return new BankException($this->name().' a répondu dans une forme que l\'app ne connaît pas encore.', detail: $what.' : '.self::shape($json));
    }

    protected function detail(string $what, Response $response, mixed $json): string
    {
        $said = is_array($json) ? ($json['error'] ?? $json['message'] ?? $json['title'] ?? null) : null;

        return $what.' : HTTP '.$response->status().(is_string($said) ? ' · '.mb_substr($said, 0, 120) : '').' · '.self::shape($json);
    }

    /** Noms des champs, sans aucune valeur. */
    protected static function shape(mixed $json): string
    {
        if (! is_array($json)) {
            return 'pas de JSON';
        }
        $names = fn (array $a) => implode(', ', array_slice(array_map('strval', array_keys($a)), 0, 25));
        if (array_is_list($json)) {
            return 'liste de '.count($json).(is_array($json[0] ?? null) ? ' ['.$names($json[0]).']' : '');
        }
        $parts = [];
        foreach (array_slice($json, 0, 12, true) as $key => $value) {
            $parts[] = $key.(is_array($value) ? ' ['.(array_is_list($value) && is_array($value[0] ?? null) ? $names($value[0]) : $names($value)).']' : '');
        }

        return 'champs '.implode(' ; ', $parts);
    }

    /** « 0.88 », 0.88 ou « 0,88 » → 88 centimes. */
    protected static function cents(mixed $value): ?int
    {
        $value = is_string($value) ? str_replace([' ', "\u{A0}", "\u{202F}", ','], ['', '', '', '.'], $value) : $value;

        return is_numeric($value) ? (int) round((float) $value * 100) : null;
    }

    protected static function ibanEnd(mixed $iban): ?string
    {
        $iban = is_string($iban) ? preg_replace('/[^A-Za-z0-9]/', '', $iban) : '';

        return strlen((string) $iban) >= 4 ? substr((string) $iban, -4) : null;
    }
}
