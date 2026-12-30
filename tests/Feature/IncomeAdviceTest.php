<?php

namespace Tests\Feature;

use App\Models\MoneyAccount;
use App\Models\MoneyBankLink;
use App\Models\MoneyCategory;
use App\Models\MoneyGoal;
use App\Models\MoneyTransaction;
use App\Models\User;
use App\Services\IncomeAdvisor;
use App\Services\MoneyAlertService;
use App\Services\PushService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/** À chaque rentrée d'argent : une notification avec un conseil, et la page « Où va l'argent ». */
class IncomeAdviceTest extends TestCase
{
    use RefreshDatabase;

    private MoneyAccount $perso;

    private MoneyAccount $pro;

    private MoneyAccount $livret;

    /** @var list<array{title: string, body: string, url: ?string}> notifications envoyées */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00');
        $push = Mockery::mock(PushService::class);
        $push->shouldReceive('send')->andReturnUsing(function (string $title, string $body, ?string $url = null) {
            $this->sent[] = compact('title', 'body', 'url');

            return 1;
        });
        $push->shouldReceive('publicKey')->andReturn('cle');
        $this->app->instance(PushService::class, $push);
        $this->actingAs(User::factory()->create());
        $this->post(route('setup.store'), ['code' => '482913', 'code_confirmation' => '482913', 'perso_balance' => '100', 'pro_balance' => '3 000'])->assertSessionHasNoErrors();
        $this->perso = MoneyAccount::query()->where('scope', 'perso')->sole();
        $this->pro = MoneyAccount::query()->where('scope', 'pro')->sole();
        $this->livret = MoneyAccount::query()->create(['name' => 'Livret A', 'kind' => 'epargne', 'scope' => 'perso', 'opening_balance' => 200000, 'opening_on' => '2026-01-01', 'position' => 3]);
        MoneyAccount::query()->whereIn('id', [$this->perso->id, $this->pro->id])->update(['opening_on' => '2026-01-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function line(MoneyAccount $account, string $on, int $amount, string $label, ?string $category = null, string $source = 'import', array $more = []): MoneyTransaction
    {
        return MoneyTransaction::query()->create($more + [
            'account_id' => $account->id, 'occurred_on' => $on, 'amount' => $amount, 'kind' => MoneyTransaction::kindFor($amount), 'label' => $label, 'source' => $source,
            'category_id' => $category ? MoneyCategory::query()->where('name', $category)->sole()->id : null,
        ]);
    }

    /** Trois mois : 3 000 € encaissés, 1 000 € de matériaux, 1 500 € versés et 1 500 € dépensés chaque mois. Tout est déjà connu de l'app. */
    private function threeMonths(int $restaurants = 30000): void
    {
        foreach (['2026-08', '2026-09', '2026-10'] as $month) {
            $this->line($this->pro, $month.'-10', 300000, 'VIR CLIENT', 'Chantiers (paiements des devis)');
            $this->line($this->pro, $month.'-12', -100000, 'POINT P', 'Matériaux');
            foreach ([[$this->pro, -150000], [$this->perso, 150000]] as [$account, $amount]) {
                $this->line($account, $month.'-14', $amount, 'Mon salaire', null, 'manual', ['kind' => 'transfer', 'transfer_key' => 'paie-'.$month]);
            }
            $this->line($this->perso, $month.'-15', -80000, 'LOYER', 'Logement (loyer, crédit)');
            $this->line($this->perso, $month.'-16', -40000, 'LECLERC', 'Courses');
            $this->line($this->perso, $month.'-17', -$restaurants, 'PIZZERIA', 'Restaurants, sorties');
        }
        MoneyTransaction::query()->update(['created_at' => now()->subHour()]);
    }

    private function check(): void
    {
        app(MoneyAlertService::class)->check();
    }

    private function text(?string $html): string
    {
        return str_replace(["\u{202F}", "\u{00A0}"], ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES));
    }

    /** @return array<string, int> parts du conseil du moment */
    private function parts(): array
    {
        return array_column(app(IncomeAdvisor::class)->latest()['parts'], 'amount', 'key');
    }

    public function test_a_payment_sends_one_advice_without_any_amount_and_fills_the_page(): void
    {
        $this->threeMonths();
        $this->check();
        $this->assertSame([], $this->sent); // Rien de neuf : l'historique ne déclenche rien.

        $this->post(route('transactions.store'), ['type' => 'income', 'amount' => '2 500', 'account_id' => $this->pro->id, 'label' => 'Paiement <b>Dupont</b>', 'occurred_on' => '2026-11-15'])->assertSessionHasNoErrors();
        $this->check();

        // Fixe conseillé : 1 500 € de dépenses + 10 % = 1 700 €, l'avance pro d'un mois est là.
        // Sur 1 700 € : 1 400 € pour vivre (100 € déjà sur le compte), 300 € de côté.
        $this->assertCount(1, $this->sent);
        $this->assertSame('Rentrée d\'argent', $this->sent[0]['title']);
        $this->assertSame('Gardez 32 % sur le compte pro et versez-vous 68 %, dont 12 % à mettre de côté. Vos dépenses sur 30 jours : restaurants 100 %.', $this->sent[0]['body']);
        $this->assertStringNotContainsString('€', $this->sent[0]['body']);
        $this->assertStringNotContainsString('Dupont', $this->sent[0]['body']);
        $this->assertSame(route('spending'), $this->sent[0]['url']);
        $this->assertSame(['pro' => 80000, 'living' => 140000, 'safety' => 30000], $this->parts());

        $page = $this->get(route('spending'))->assertOk()->assertSee('Paiement &lt;b&gt;Dupont&lt;/b&gt;', false)->assertDontSee('<b>Dupont', false);
        $text = $this->text($page->getContent());
        $this->assertStringContainsString('Gardez 800 € sur le compte pro et versez-vous 1 700 €, dont 300 € à mettre de côté.', $text);
        $this->assertStringContainsString('Vous avez 1,3 mois de dépenses de côté, l\'objectif est 6 mois.', $text);
        $this->assertDoesNotMatchRegularExpression('/urssaf|imp[ôo]t|cotisation/i', implode(' ', array_column(app(IncomeAdvisor::class)->latest()['parts'], 'text')).$this->sent[0]['body']);
        $this->get(route('dashboard'))->assertOk()->assertSee('reçus : quoi en faire ?');

        // Une fois versé, le conseil donné ne change pas en cours de route.
        $this->post(route('transactions.store'), ['type' => 'transfer', 'amount' => '1 700', 'account_id' => $this->pro->id, 'to_account_id' => $this->perso->id, 'occurred_on' => '2026-11-15'])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->sent);
        $this->assertSame(['pro' => 80000, 'living' => 140000, 'safety' => 30000], $this->parts());

        // Le client suivant : le fixe du mois est déjà versé.
        $this->line($this->pro, '2026-11-15', 90000, 'VIR MARTIN', null, 'banque');
        $this->check();
        $this->assertStringStartsWith('Gardez tout sur le compte pro : vous vous êtes déjà versé votre fixe du mois.', $this->sent[1]['body']);
        $this->assertStringContainsString('Rentrées d\'avant', $this->get(route('spending'))->getContent());

        // Rentrée supprimée : son conseil disparaît.
        MoneyTransaction::query()->where('label', 'VIR MARTIN')->sole()->delete();
        $this->assertSame(250000, app(IncomeAdvisor::class)->latest()['amount']);
    }

    public function test_a_small_payment_goes_home_when_the_business_account_is_safe(): void
    {
        $this->threeMonths();
        $this->line($this->pro, '2026-11-15', 50000, 'VIR PETIT', null, 'manual');
        $this->check();
        $this->assertStringStartsWith('Versez-vous tout, dont 10 % à mettre de côté : le compte pro a déjà assez d\'avance.', $this->sent[0]['body']);
        $this->assertSame(['living' => 45000, 'safety' => 5000], $this->parts());
        $this->assertStringContainsString('Il manquera encore 950 € : gardez les envies pour la prochaine rentrée.', $this->text(app(IncomeAdvisor::class)->latest()['parts'][0]['text']));
    }

    public function test_amounts_and_top_categories_are_in_the_notification_when_asked(): void
    {
        $this->threeMonths();
        app(Settings::class)->set(['argent.push_amounts' => true]);
        $this->line($this->pro, '2026-11-02', -60000, 'POINT P', 'Matériaux');
        $this->line($this->perso, '2026-11-05', -30000, 'LECLERC', 'Courses');
        $this->line($this->perso, '2026-11-06', -10000, 'PIZZERIA', 'Restaurants, sorties');
        $this->line($this->perso, '2026-11-07', -5000, 'CINEMA', 'Loisirs, vacances');
        $this->line($this->pro, '2026-11-14', 250000, 'VIR DUPONT', null, 'banque');
        $this->check();
        $this->assertStringStartsWith('+2 500 € (VIR DUPONT). Gardez 800 € sur le compte pro et versez-vous 1 700 €', $this->sent[0]['body']);
        $this->assertStringEndsWith('Vos dépenses sur 30 jours : matériaux 600 €, restaurants 400 €, courses 300 €.', $this->sent[0]['body']);
    }

    public function test_only_real_and_recent_income_triggers_an_advice(): void
    {
        $this->threeMonths();
        $this->line($this->pro, '2026-11-14', 1500, 'INTERETS');
        $this->line($this->perso, '2026-11-14', 4990, 'AMAZON', 'Remboursements');
        $this->line($this->livret, '2026-11-14', 50000, 'VERSEMENT');
        $this->line($this->pro, '2026-11-01', 180000, 'VIR ANCIEN RELEVE');
        // Virement entre ses comptes arrivé par deux relevés.
        $this->line($this->pro, '2026-11-13', -70000, 'VIR MATT');
        $this->line($this->perso, '2026-11-14', 70000, 'VIR MATT');
        // Versement de myPOS sur Qonto : ventes déjà comptées.
        $qonto = MoneyBankLink::query()->create(['provider' => 'qonto', 'external_id' => 'q', 'name' => 'Qonto', 'account_id' => $this->pro->id]);
        $mypos = MoneyAccount::query()->create(['name' => 'myPOS', 'kind' => 'courant', 'scope' => 'pro', 'opening_balance' => 0, 'opening_on' => '2026-01-01', 'position' => 4]);
        MoneyBankLink::query()->create(['provider' => 'mypos', 'external_id' => 'm', 'name' => 'myPOS', 'account_id' => $mypos->id]);
        $this->line($this->pro, '2026-11-14', 45000, 'MYPOS EUROPE LTD', null, 'banque', ['bank_link_id' => $qonto->id, 'bank_ref' => 'qonto:1']);
        $this->check();
        $this->assertSame([], $this->sent);

        // Notifications coupées : le conseil est quand même sur la page.
        app(Settings::class)->set(['alerts.income' => false]);
        $this->line($this->pro, '2026-11-15', 60000, 'VIR DURAND', null, 'banque', ['bank_link_id' => $qonto->id, 'bank_ref' => 'qonto:2']);
        $this->check();
        $this->assertSame([], $this->sent);
        $this->get(route('spending'))->assertOk()->assertSee('VIR DURAND');
    }

    public function test_night_transfers_wait_for_the_morning_and_come_together(): void
    {
        $this->threeMonths();
        $this->check();
        Carbon::setTestNow('2026-11-16 03:15');
        $this->line($this->pro, '2026-11-16', 60000, 'VIR DURAND', null, 'banque');
        $this->check();
        Carbon::setTestNow('2026-11-16 04:30');
        $this->line($this->pro, '2026-11-16', 40000, 'VIR LEROY', null, 'banque');
        $this->check();
        $this->assertSame([], $this->sent);
        $this->assertSame(100000, app(IncomeAdvisor::class)->latest()['amount']); // déjà sur la page

        Carbon::setTestNow('2026-11-16 08:30');
        $this->artisan('app:argent-alertes')->assertSuccessful();
        $this->artisan('app:argent-alertes')->assertSuccessful();
        $this->assertSame(['Rentrées d\'argent'], array_column($this->sent, 'title'));
    }

    public function test_personal_income_covers_overdraft_life_savings_goals_then_the_rest(): void
    {
        $this->threeMonths();
        $this->perso->update(['opening_balance' => -20000]);
        MoneyGoal::query()->create(['name' => 'Camion <i>', 'kind' => 'epargne', 'target' => 120000, 'saved' => 0, 'deadline' => '2027-05-15']);
        $this->livret->update(['opening_balance' => 880000]);
        $this->line($this->perso, '2026-11-15', 400000, 'PRIME', null, 'manual');
        $this->check();

        // −200 € : le découvert ; 1 500 € : un mois ; 200 € : il manque peu aux 9 000 € de précaution ; 200 € : 1 200 € en 6 mois ; le reste est libre.
        $this->assertSame(['overdraft' => 20000, 'living' => 150000, 'safety' => 20000, 'goal' => 20000, 'free' => 190000], $this->parts());
        $this->assertSame(400000, array_sum($this->parts()));
        $this->get(route('spending'))->assertOk()->assertSee('Objectif « Camion &lt;i&gt; »', false)->assertDontSee('Camion <i>', false);
    }

    public function test_without_known_expenses_the_advice_stays_simple(): void
    {
        $this->line($this->perso, '2026-11-15', 100001, 'PAIE', null, 'manual');
        $this->check();
        $this->assertSame(['living' => 50001, 'safety' => 20000, 'free' => 30000], $this->parts());

        $this->line($this->pro, '2026-11-15', 100000, 'VIR CLIENT', null, 'manual');
        $this->check();
        $this->assertStringStartsWith('Gardez tout sur le compte pro : il me manque vos dépenses perso', $this->sent[1]['body']);
    }

    public function test_spending_by_category_is_grouped_and_compared_with_usual(): void
    {
        $this->threeMonths(10000);
        $this->line($this->perso, '2026-11-02', -80000, 'LOYER', 'Logement (loyer, crédit)');
        $this->line($this->perso, '2026-11-05', -20000, 'LECLERC', 'Courses');
        $this->line($this->perso, '2026-11-08', -30000, 'PIZZERIA', 'Restaurants, sorties');
        $this->line($this->perso, '2026-11-09', -5000, 'DIVERS');
        $this->line($this->pro, '2026-11-10', -65000, 'POINT P', 'Matériaux');
        // Virement entre ses comptes, pas encore confirmé : pas une dépense.
        $this->line($this->pro, '2026-11-11', -90000, 'VIR MATT');
        $this->line($this->perso, '2026-11-11', 90000, 'VIR MATT');

        $page = $this->get(route('spending', ['periode' => 'mois']))->assertOk();
        $spent = $page->viewData('spent');
        $this->assertSame(200000, $spent['total']);
        $this->assertSame(['needs' => 100000, 'wants' => 30000, 'pro' => 65000, 'other' => 5000], $spent['groups']->map(fn ($g) => $g['amount'])->all());
        $this->assertSame([50, 15, 33, 3], $spent['groups']->pluck('share')->all());
        $this->assertSame(1, $spent['transfers']);
        $page->assertSee('1 virement entre vos comptes');
        $this->assertStringContainsString('Où faire des économies', $page->getContent());

        // Mois dernier : comparé aux mois d'avant, rien d'inhabituel.
        $last = $this->get(route('spending', ['periode' => 'dernier']))->assertOk()->viewData('spent');
        $this->assertSame([230000, 230000, 0], [$last['total'], $last['usual'], $last['change']]);

        $this->assertSame(65000, $this->get(route('spending', ['periode' => 'mois', 'vue' => 'pro']))->assertOk()->viewData('spent')['total']);
        foreach (['30j', 'trimestre', 'annee', 'nimporte'] as $period) {
            $this->get(route('spending', ['periode' => $period, 'vue' => 'all']))->assertOk();
        }
    }

    public function test_an_empty_app_explains_what_will_come(): void
    {
        $this->get(route('spending'))->assertOk()->assertSee('À votre prochaine rentrée d\'argent', false)->assertSee('Aucune dépense sur cette période');
        $this->get(route('settings'))->assertOk()->assertSee('name="alerts_income"', false);
    }
}
