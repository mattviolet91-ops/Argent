<?php

namespace Tests\Feature;

use App\Models\MoneyAccount;
use App\Models\MoneyBankLink;
use App\Models\MoneyCategory;
use App\Models\MoneyRecurring;
use App\Models\MoneyTransaction;
use App\Models\Setting;
use App\Models\User;
use App\Services\Banks\QontoClient;
use App\Services\BankSyncService;
use App\Services\MoneyImportService;
use App\Services\MoneySyncService;
use App\Services\PushService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/** Banques en direct : Qonto et myPOS (fausses banques, qui répondent comme les vraies). */
class BankLiveTest extends TestCase
{
    use RefreshDatabase;

    private const LOGIN = 'matts-couverture-1234';

    private const SECRET = 'cle-tres-secrete-9876';

    /** Opérations chez Qonto, solde disponible en euros, clé acceptée. */
    private array $qonto = [];

    private float $qontoBalance = 0;

    private bool $keyWorks = true;

    /** Opérations chez myPOS ; ancienne forme de réponse (« transactions », « pagination »). */
    private array $mypos = [];

    private bool $myposOld = false;

    private array $devis = ['payments' => [], 'expenses' => [], 'summary' => []];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 14:00');
        $this->app->instance(PushService::class, Mockery::spy(PushService::class));
        $this->actingAs(User::factory()->create());
        $this->post(route('setup.store'), ['code' => '482913', 'code_confirmation' => '482913', 'perso_balance' => '1 000', 'pro_balance' => '500'])->assertSessionHasNoErrors();
        Http::preventStrayRequests();
        Http::fake([
            'thirdparty.qonto.com/*' => fn (Request $r) => $this->fakeQonto($r),
            'auth-api.mypos.com/oauth/token' => fn (Request $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode(self::LOGIN.':'.self::SECRET)) && $r['grant_type'] === 'client_credentials'
                ? Http::response(['access_token' => 'jeton', 'token_type' => 'Bearer', 'expires_in' => 3600])
                : Http::response(['error' => 'invalid_grant'], 400),
            'transactions-api.mypos.com/*' => fn (Request $r) => $this->fakeMypos($r),
            'devis.test/*' => fn () => Http::response($this->devis),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fakeQonto(Request $request)
    {
        if (! $this->keyWorks || ! $request->hasHeader('Authorization', self::LOGIN.':'.self::SECRET)) {
            return Http::response(['message' => 'Invalid credentials'], 401);
        }
        if (str_contains($request->url(), '/v2/organization')) {
            return Http::response(['organization' => ['slug' => 'x', 'bank_accounts' => [
                ['id' => 'acc-1', 'name' => 'Compte principal', 'iban' => 'FR7616798000010000005663951', 'currency' => 'EUR', 'balance' => $this->qontoBalance + 40, 'authorized_balance' => $this->qontoBalance, 'status' => 'active', 'main' => true, 'is_external_account' => false],
                ['id' => 'acc-2', 'name' => 'Ancien', 'currency' => 'EUR', 'balance' => 0, 'authorized_balance' => 0, 'status' => 'closed', 'is_external_account' => false],
                ['id' => 'acc-3', 'name' => 'Autre banque', 'currency' => 'EUR', 'balance' => 9, 'authorized_balance' => 9, 'status' => 'active', 'is_external_account' => true],
            ]]]);
        }
        $url = rawurldecode($request->url());
        preg_match('/[?&]page=(\d+)/', $url, $page);
        preg_match_all('/status\[\]=(\w+)/', $url, $statuses);
        $rows = array_values(array_filter($this->qonto, fn ($t) => in_array($t['status'], $statuses[1], true)
            && (! preg_match('/updated_at_from=([^&]+)/', $url, $m) || $t['updated_at'] >= $m[1])
            && (! preg_match('/emitted_at_from=([^&]+)/', $url, $m) || $t['emitted_at'] >= $m[1])));
        $this->assertStringContainsString('bank_account_id=acc-1', $url);
        $current = (int) $page[1];

        // Pages de 2 : l'app doit suivre « next_page » jusqu'au bout.
        return Http::response(['transactions' => array_slice($rows, ($current - 1) * 2, 2), 'meta' => ['current_page' => $current, 'next_page' => $current * 2 < count($rows) ? $current + 1 : null]]);
    }

    private function fakeMypos(Request $request)
    {
        if (! $request->hasHeader('Authorization', 'Bearer jeton') || ! $request->hasHeader('API-Key', self::LOGIN) || ! $request->hasHeader('X-Request-ID')) {
            return Http::response(['error' => 'Unauthorized.'], 401);
        }
        if (str_contains($request->url(), '/accounts')) {
            return Http::response(['items' => [
                ['account_number' => '50480563548', 'iban' => 'IE27MPOS99039012345678', 'currency' => 'EUR', 'name' => 'EUR Account', 'is_reserve' => false, 'is_suspense_account' => false],
                ['account_number' => '50480563549', 'iban' => '50480563549', 'currency' => 'EUR', 'name' => 'Reserve', 'is_reserve' => true, 'is_suspense_account' => false],
            ], 'page' => 1, 'has_next_page' => false]);
        }
        $rows = array_values(array_filter($this->mypos, fn ($t) => substr($t['date'], 0, 10) >= $request['from_date']));
        $page = (int) $request['page'];

        return Http::response($this->myposOld
            ? ['transactions' => array_slice($rows, ($page - 1) * 2, 2), 'pagination' => ['page' => $page, 'size' => 2, 'total' => count($rows)]]
            : ['items' => array_slice($rows, ($page - 1) * 2, 2), 'page' => $page, 'has_next_page' => $page * 2 < count($rows)]);
    }

    private function q(string $id, string $at, float $amount, string $label, array $more = []): array
    {
        return $this->qonto[$id] = $more + [
            'id' => $id, 'transaction_id' => 'x-'.$id, 'amount' => abs($amount), 'side' => $amount < 0 ? 'debit' : 'credit', 'operation_type' => 'card', 'currency' => 'EUR',
            'label' => $label, 'emitted_at' => $at.'T09:00:00.000Z', 'settled_at' => $at.'T10:00:00.000Z', 'updated_at' => $at.'T10:00:00.000Z', 'status' => 'completed', 'note' => null, 'reference' => null, 'category' => 'other',
        ];
    }

    private function m(int $id, string $at, float $amount, string $description, string $type = '013'): void
    {
        $this->mypos[$id] = ['id' => $id, 'date' => $at.'T10:52:36', 'payment_reference' => 'POSA'.$id, 'transaction_type' => $type, 'transaction_currency' => 'EUR', 'transaction_amount' => abs($amount),
            'sign' => $amount < 0 ? ($this->myposOld ? 'D' : 'Debit') : ($this->myposOld ? 'C' : 'Credit'), 'account_number' => '50480563548', 'billing_descriptor' => 'MATTS COUVERTURE', 'description' => $description];
    }

    private function linkQonto(string|int $account = 'new', string $since = '12'): MoneyBankLink
    {
        $this->post(route('banks.key', 'qonto'), ['qonto_login' => self::LOGIN, 'qonto_secret' => self::SECRET])->assertSessionHasNoErrors();
        $link = MoneyBankLink::query()->where('provider', 'qonto')->sole();
        $this->post(route('banks.connect', $link), ['app_account' => $account, 'since' => $since])->assertSessionHasNoErrors();

        return $link->refresh();
    }

    private function linkMypos(string|int $account = 'new', string $balance = '1 000,00'): MoneyBankLink
    {
        $this->post(route('banks.key', 'mypos'), ['mypos_login' => self::LOGIN, 'mypos_secret' => self::SECRET])->assertSessionHasNoErrors();
        $link = MoneyBankLink::query()->where('provider', 'mypos')->sole();
        $this->post(route('banks.connect', $link), ['app_account' => $account, 'since' => '12', 'bank_balance' => $balance])->assertSessionHasNoErrors();

        return $link->refresh();
    }

    private function pro(): MoneyAccount
    {
        return MoneyAccount::query()->where('name', 'Compte pro')->sole();
    }

    private function add(MoneyAccount $account, string $on, int $amount, string $label, string $source = 'import', array $more = []): MoneyTransaction
    {
        return MoneyTransaction::query()->create($more + ['account_id' => $account->id, 'occurred_on' => $on, 'amount' => $amount, 'kind' => MoneyTransaction::kindFor($amount), 'label' => $label, 'source' => $source]);
    }

    public function test_key_is_tried_kept_encrypted_and_never_shown(): void
    {
        $this->get(route('banks.index'))->assertOk()->assertSee('Qonto')->assertSee('myPOS')->assertSee('Portefeuille espèces');

        // Mauvaise clé : expliqué, et plus aucun essai automatique avec elle.
        $this->from(route('banks.index'))->post(route('banks.key', 'qonto'), ['qonto_login' => self::LOGIN, 'qonto_secret' => 'mauvaise'])->assertSessionHasErrors('qonto_secret');
        $page = $this->get(route('banks.index'))->assertOk()->assertSee('clé refusée');
        $this->assertStringNotContainsString('mauvaise', $page->getContent());
        Http::assertSentCount(1);
        $this->artisan('app:argent-banques')->assertSuccessful();
        Http::assertSentCount(1);

        // Bonne clé, collée d'un bloc : seul le compte ouvert chez Qonto est proposé.
        $this->post(route('banks.key', 'qonto'), ['qonto_login' => self::LOGIN.':'.self::SECRET])->assertSessionHasNoErrors();
        $this->assertSame(['acc-1'], MoneyBankLink::query()->pluck('external_id')->all());
        $page = $this->get(route('banks.index'))->assertOk()->assertSee('Compte principal ····3951')->assertSee('Suivre ce compte en direct')->assertDontSee('clé refusée')->getContent();
        $this->assertStringNotContainsString(self::SECRET, $page);
        $this->assertStringNotContainsString(self::LOGIN, $page);
        $stored = Setting::query()->where('key', 'like', 'banks.%')->get()->toJson();
        $this->assertStringNotContainsString(self::SECRET, $stored);
        $this->assertStringNotContainsString(self::LOGIN, $stored);
        $this->assertDatabaseMissing('activity_log', ['description' => self::SECRET]);

        // Effacée : plus rien ne part.
        $this->delete(route('banks.forget', 'qonto'))->assertSessionHasNoErrors();
        $this->assertFalse(app(QontoClient::class)->isConfigured());
        $this->assertSame(0, MoneyBankLink::query()->count());
    }

    public function test_operations_arrive_once_and_known_ones_are_recognized(): void
    {
        $pro = $this->pro();
        $perso = MoneyAccount::query()->where('name', 'Compte perso')->sole();
        $materials = MoneyCategory::query()->where('type', 'expense')->firstOrFail();
        app(MoneyImportService::class)->learn('POINT P PARIS', $materials->id);
        // Déjà dans l'app : ligne de relevé, dépense fixe du 24, paiement des devis noté sur l'autre compte.
        $imported = $this->add($pro, '2026-12-02', -4520, 'CB LEROY MERLIN 02/12', more: ['category_id' => $materials->id]);
        $rent = MoneyRecurring::query()->create(['label' => 'Assurance', 'amount' => -8000, 'account_id' => $pro->id, 'frequency' => 'mensuel', 'next_on' => '2027-01-24', 'active' => true]);
        $planned = $this->add($pro, '2026-12-24', -8000, 'Assurance', 'recurring', ['recurring_id' => $rent->id]);
        $paid = $this->add($perso, '2026-12-10', 120000, 'Paiement M. Durand · facture FAC-1', 'devis', ['source_ref' => 'payment:1']);

        $this->q('a', '2026-01-15', 300, 'Vieux client');
        $this->q('b', '2026-12-03', -45.20, 'LEROY MERLIN');
        $this->q('c', '2026-12-17', 1200, 'M DURAND', ['operation_type' => 'income', 'reference' => 'FAC-1']);
        $this->q('d', '2026-12-26', -80, 'MAAF ASSURANCES', ['operation_type' => 'direct_debit']);
        $this->q('e', '2026-12-29', -61.30, 'POINT P PARIS 12', ['note' => 'Tuiles']);
        $this->q('f', '2026-12-30', -20, 'STATION TOTAL', ['status' => 'pending', 'settled_at' => null]);
        $this->q('g', '2026-12-30', 500, 'Virement annoncé', ['status' => 'pending', 'settled_at' => null]);
        $this->q('h', '2025-11-01', -10, 'Trop ancien');
        $this->qontoBalance = 2345.67;

        $link = $this->linkQonto($pro->id);

        $this->assertSame($link->id, $imported->refresh()->bank_link_id);
        $this->assertSame('CB LEROY MERLIN 02/12', $imported->label);
        $this->assertNotNull($planned->refresh()->bank_ref);
        // Le paiement des devis suit la banque : même mouvement, sur le compte où l'argent est arrivé.
        $this->assertSame([$pro->id, 'qonto:c', 'devis'], [$paid->refresh()->account_id, $paid->bank_ref, $paid->source]);
        $new = MoneyTransaction::query()->where('source', 'banque')->orderBy('occurred_on')->get();
        $this->assertSame(['Vieux client', 'POINT P PARIS 12', 'STATION TOTAL'], $new->pluck('label')->all());
        $this->assertSame([$materials->id, 'Tuiles', '2026-12-29'], [$new[1]->category_id, $new[1]->notes, $new[1]->occurred_on->toDateString()]);
        $this->assertSame(234567, $pro->refresh()->balance());
        $this->assertSame('2025-12-30', $pro->opening_on->toDateString());

        // Toutes les 15 minutes : rien en double, et seulement ce qui a bougé est demandé.
        $total = MoneyTransaction::query()->count();
        Carbon::setTestNow('2026-12-30 14:15');
        $this->artisan('app:argent-banques')->assertSuccessful();
        $this->assertSame($total, MoneyTransaction::query()->count());
        $asked = rawurldecode(Http::recorded(fn (Request $r) => str_contains($r->url(), 'updated_at_from'))->last()[0]->url());
        $this->assertStringContainsString('updated_at_from=2026-12-23T13:00:00Z', $asked);
        $this->assertStringContainsString('status[]=declined', $asked);

        // Paiement en cours : montant définitif ; achat annulé : retiré ; virement arrivé : ajouté.
        $this->q('f', '2026-12-30', -22.50, 'STATION TOTAL', ['updated_at' => '2026-12-30T14:20:00.000Z']);
        $this->q('e', '2026-12-29', -61.30, 'POINT P PARIS 12', ['status' => 'reversed', 'updated_at' => '2026-12-30T14:20:00.000Z']);
        $this->q('g', '2026-12-30', 500, 'Virement annoncé', ['updated_at' => '2026-12-30T14:20:00.000Z']);
        $this->qontoBalance = 2904.47;
        Carbon::setTestNow('2026-12-30 14:30');
        $this->post(route('banks.refresh'))->assertSessionHasNoErrors();
        $this->assertSame(-2250, MoneyTransaction::query()->where('bank_ref', 'qonto:f')->sole()->amount);
        $this->assertDatabaseMissing('money_transactions', ['bank_ref' => 'qonto:e']);
        $this->assertSame(50000, MoneyTransaction::query()->where('bank_ref', 'qonto:g')->sole()->amount);
        $this->assertSame(290447, $pro->refresh()->balance());

        // Supprimé à la main : la banque ne le remet pas ; son solde, lui, reste juste.
        $this->delete(route('transactions.destroy', MoneyTransaction::query()->where('bank_ref', 'qonto:f')->sole()))->assertSessionHasNoErrors();
        $this->post(route('banks.refresh'))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('money_transactions', ['bank_ref' => 'qonto:f']);
        $this->assertSame(290447, $pro->refresh()->balance());

        foreach ([route('banks.index'), route('dashboard'), route('accounts.index'), route('accounts.show', $pro), route('transactions.edit', $paid), route('transactions.index')] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get(route('dashboard'))->assertSee('Comptes en direct');
        $this->get(route('accounts.index'))->assertSee('En direct');
    }

    public function test_bank_operation_keeps_its_amount_when_edited(): void
    {
        $this->q('a', '2026-12-20', -50, 'BRICO DEPOT');
        $this->linkQonto();
        $t = MoneyTransaction::query()->where('bank_ref', 'qonto:a')->sole();
        $this->get(route('transactions.edit', $t))->assertOk()->assertSee('Vient de votre banque en direct');
        $this->put(route('transactions.update', $t), ['type' => 'income', 'amount' => '999', 'occurred_on' => '2026-01-01', 'label' => 'Vis', 'tags' => 'Dupont'])->assertSessionHasNoErrors();
        $this->assertSame([-5000, '2026-12-20', 'Vis', ['Dupont']], [$t->refresh()->amount, $t->occurred_on->toDateString(), $t->label, $t->tags->pluck('name')->all()]);
    }

    public function test_quote_payment_noted_after_the_bank_is_not_counted_twice(): void
    {
        $settings = app(Settings::class);
        $this->put(route('settings.devis'), ['devis_url' => 'https://devis.test', 'devis_token' => 'mc_cle'])->assertSessionHasNoErrors();
        $this->assertSame($this->pro()->id, (int) $settings->get('argent.sync_account_id'));
        $this->q('a', '2026-12-18', 850, 'MME PETIT', ['operation_type' => 'income']);
        $this->qontoBalance = 1350;
        $link = $this->linkQonto();

        $this->devis['payments'] = [['id' => 5, 'date' => '2026-12-15', 'amount' => 85000, 'method' => 'virement', 'client' => 'Mme Petit', 'invoice' => 'FAC-9']];
        app(MoneySyncService::class)->run();
        app(MoneySyncService::class)->run();
        $t = MoneyTransaction::query()->where('amount', 85000)->sole();
        $this->assertSame(['devis', 'payment:5', 'qonto:a', 'Paiement Mme Petit · facture FAC-9', $link->account_id], [$t->source, $t->source_ref, $t->bank_ref, $t->label, $t->account_id]);

        // Paiement effacé des devis : l'argent est bien à la banque, l'opération reste.
        $this->devis['payments'] = [];
        app(MoneySyncService::class)->run();
        $this->assertSame(['banque', null], [$t->refresh()->source, $t->source_ref]);
    }

    public function test_fixed_expense_paid_early_or_at_a_new_price(): void
    {
        $account = $this->pro();
        $early = MoneyRecurring::query()->create(['label' => 'Leasing camion', 'amount' => -32000, 'account_id' => $account->id, 'frequency' => 'mensuel', 'next_on' => '2027-01-02', 'active' => true]);
        $phone = MoneyRecurring::query()->create(['label' => 'Free Mobile', 'amount' => -1999, 'account_id' => $account->id, 'frequency' => 'mensuel', 'next_on' => '2027-01-28', 'active' => true]);
        $this->add($account, '2026-12-28', -1999, 'Free Mobile', 'recurring', ['recurring_id' => $phone->id]);
        $this->q('a', '2026-12-30', -320, 'LEASECOM');
        $this->q('b', '2026-12-29', -21.99, 'FREE MOBILE');
        $this->linkQonto($account->id);

        $this->assertSame('2027-02-02', $early->refresh()->next_on->toDateString());
        $this->assertSame($early->id, MoneyTransaction::query()->where('bank_ref', 'qonto:a')->sole()->recurring_id);
        $this->assertSame(-2199, $phone->refresh()->amount);
        $this->assertSame([-2199], MoneyTransaction::query()->where('recurring_id', $phone->id)->pluck('amount')->all());
        // À la date prévue, rien ne s'ajoute une deuxième fois.
        Carbon::setTestNow('2027-01-02 07:00');
        $this->assertSame(0, app(MoneySyncService::class)->runRecurring());
    }

    public function test_cash_withdrawals_go_to_the_wallet(): void
    {
        $this->post(route('banks.cash'), ['cash_balance' => '120,50', 'cash_scope' => 'perso'])->assertSessionHasNoErrors();
        $wallet = MoneyAccount::query()->where('kind', 'especes')->sole();
        $this->assertSame([12050, $wallet->id], [$wallet->balance(), (int) app(Settings::class)->get('argent.cash_account_id')]);

        $this->q('a', '2026-12-30', -100, 'RETRAIT DAB PARIS', ['category' => 'atm']);
        $this->q('b', '2026-12-30', -1, 'Frais de retrait', ['category' => 'atm', 'operation_type' => 'qonto_fee']);
        $link = $this->linkQonto();
        $this->assertSame(22050, $wallet->refresh()->balance());
        $out = MoneyTransaction::query()->where('bank_ref', 'qonto:a')->sole();
        $this->assertSame('transfer', $out->kind);
        $this->assertSame('expense', MoneyTransaction::query()->where('bank_ref', 'qonto:b')->sole()->kind);
        $this->get(route('banks.index'))->assertOk()->assertSee('Portefeuille espèces')->assertDontSee('Ajouter mon portefeuille');

        // Lien annulé avec ses opérations : le portefeuille et le compte reviennent comme avant.
        $account = $link->account;
        $this->delete(route('banks.unlink', $link), ['remove' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(0, MoneyTransaction::query()->count());
        $this->assertSame(12050, $wallet->refresh()->balance());
        $this->assertSame(0, $account->refresh()->balance());
    }

    public function test_unlinking_gives_back_noted_operations_and_opening_balance(): void
    {
        $pro = $this->pro();
        $noted = $this->add($pro, '2026-12-30', -4520, 'Leroy Merlin', 'manual');
        $this->q('a', '2026-12-30', -45.20, 'LEROY MERLIN');
        $this->q('b', '2026-12-01', 90, 'Client');
        $this->qontoBalance = 77;
        $link = $this->linkQonto($pro->id);
        $this->assertSame(7700, $pro->refresh()->balance());
        $this->delete(route('banks.unlink', $link), ['remove' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([$noted->id], MoneyTransaction::query()->pluck('id')->all());
        $this->assertNull($noted->refresh()->bank_ref);
        $this->assertSame([50000, '2026-12-30', 45480], [$pro->refresh()->opening_balance, $pro->opening_on->toDateString(), $pro->balance()]);
    }

    public function test_mypos_balance_is_noted_once_then_follows_each_operation(): void
    {
        foreach ([false, true] as $old) {
            $this->myposOld = $old;
            $this->mypos = [];
            $this->m(1, '2026-12-20', 250, 'MATTS COUVERTURE - 000071 / Payment on TID 80111029, 250.00 EUR');
            $this->m(2, '2026-12-20', -4.23, 'Fee, -4.23 EUR', '501');
            $this->m(3, '2026-12-22', -9.69, 'AUCHAN, -9.69 EUR');
            $link = $this->linkMypos();
            $account = $link->account;
            $this->assertSame(['MATTS COUVERTURE - 000071 / Payment on TID 80111029', 'Fee', 'AUCHAN'], $link->transactions()->orderBy('bank_ref')->pluck('label')->all());
            $this->assertSame([25000, -423, -969], $link->transactions()->orderBy('bank_ref')->pluck('amount')->all());
            $this->assertSame(100000, $account->balance());

            $this->m(4, '2026-12-30', 100, 'MATTS COUVERTURE - 000072 / Payment on TID 80111029, 100.00 EUR');
            foreach ([1, 2] as $again) {
                $this->post(route('banks.refresh'))->assertSessionHasNoErrors();
                $this->assertSame(110000, $account->refresh()->balance());
                $this->assertSame(4, $link->transactions()->count());
            }
            $this->put(route('banks.balance', $link), ['bank_balance' => '1 080,10'])->assertSessionHasNoErrors();
            $this->assertSame(108010, $account->refresh()->balance());
            $this->delete(route('banks.unlink', $link), ['remove' => '1']);
        }
    }

    public function test_wrong_mypos_key_and_unknown_answers_are_explained(): void
    {
        $this->post(route('banks.key', 'mypos'), ['mypos_login' => 'autre', 'mypos_secret' => self::SECRET])->assertSessionHasErrors(['mypos_secret' => 'Clé refusée par myPOS : vérifiez l\'identifiant et la clé secrète, ou créez-en une nouvelle.']);

        $this->mypos[1] = ['id' => 1, 'date' => '2026-12-20', 'valeur' => 1234.56, 'account_number' => '50480563548', 'description' => 'SECRET CLIENT'];
        $this->post(route('banks.key', 'mypos'), ['mypos_login' => self::LOGIN, 'mypos_secret' => self::SECRET])->assertSessionHasNoErrors();
        $this->post(route('banks.connect', MoneyBankLink::query()->sole()), ['app_account' => 'new', 'since' => '12', 'bank_balance' => '10'])->assertSessionHasErrors('bank');
        $error = app(BankSyncService::class)->clients()['mypos']->error();
        $this->assertStringContainsString('valeur', $error['detail']);
        $this->assertStringNotContainsString('1234', $error['detail']);
        $this->assertStringNotContainsString('SECRET', $error['detail']);
        $this->get(route('banks.index'))->assertOk()->assertSee('Copier les détails');
        $this->get(route('dashboard'))->assertOk()->assertSee('Banque à vérifier');
        $this->assertSame(0, MoneyTransaction::query()->count());
    }

    public function test_transfers_between_the_two_banks_are_asked_once_then_linked(): void
    {
        $this->m(1, '2026-12-10', -700, 'Transfer to IBAN');
        $this->q('a', '2026-12-11', 700, 'MATTS COUVERTURE', ['operation_type' => 'income']);
        $mypos = $this->linkMypos();
        $qonto = $this->linkQonto();
        $group = $mypos->account_id.'_'.$qonto->account_id;
        $this->assertSame(2, MoneyTransaction::query()->real()->count());
        $this->post(route('advisor.answer'), ['question' => 'transfer:'.$group, 'answer' => 'yes'])->assertSessionHasNoErrors();
        $this->assertSame(0, MoneyTransaction::query()->real()->count());

        // Le mois suivant : reliés tout seuls, dès que les deux côtés sont arrivés.
        $this->m(2, '2026-12-29', -900, 'Transfer to IBAN');
        $this->q('b', '2026-12-30', 900, 'MATTS COUVERTURE', ['operation_type' => 'income']);
        $this->post(route('banks.refresh'))->assertSessionHasNoErrors();
        $this->assertSame(4, MoneyTransaction::query()->where('kind', 'transfer')->count());
        $this->assertSame(0, MoneyTransaction::query()->real()->count());
    }

    public function test_one_app_account_follows_only_one_bank_account(): void
    {
        $this->linkQonto($this->pro()->id);
        $this->post(route('banks.key', 'mypos'), ['mypos_login' => self::LOGIN, 'mypos_secret' => self::SECRET]);
        $link = MoneyBankLink::query()->where('provider', 'mypos')->sole();
        $this->post(route('banks.connect', $link), ['app_account' => $this->pro()->id, 'since' => '3', 'bank_balance' => '1'])->assertSessionHasErrors('app_account');
        $this->post(route('banks.connect', $link), ['app_account' => 'new', 'since' => '3'])->assertSessionHasErrors('bank_balance');
        $this->assertNull($link->refresh()->account_id);
    }
}
