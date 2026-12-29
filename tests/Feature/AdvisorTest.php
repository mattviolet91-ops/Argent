<?php

namespace Tests\Feature;

use App\Models\MoneyAccount;
use App\Models\MoneyCategory;
use App\Models\MoneyCredit;
use App\Models\MoneyRecurring;
use App\Models\MoneyTransaction;
use App\Models\User;
use App\Services\AdvisorMemory;
use App\Services\AdvisorProfile;
use App\Services\MoneyAdvisorService;
use App\Services\PushService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/** Le conseiller : bilan noté, conseils chiffrés et classés, à partir des vrais chiffres. */
class AdvisorTest extends TestCase
{
    use RefreshDatabase;

    private MoneyAccount $perso;

    private MoneyAccount $pro;

    private MoneyAccount $livret;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-15 10:00');
        $this->app->instance(PushService::class, Mockery::spy(PushService::class));
        $this->actingAs(User::factory()->create());
        $this->post(route('setup.store'), ['code' => '482913', 'code_confirmation' => '482913', 'perso_balance' => '1 500', 'pro_balance' => '3 000'])->assertSessionHasNoErrors();
        $this->perso = MoneyAccount::query()->where('scope', 'perso')->firstOrFail();
        $this->pro = MoneyAccount::query()->where('scope', 'pro')->firstOrFail();
        $this->livret = MoneyAccount::query()->create(['name' => 'Livret A', 'kind' => 'epargne', 'scope' => 'perso', 'opening_balance' => 200000, 'opening_on' => '2026-01-01', 'position' => 3]);
        MoneyAccount::query()->whereIn('id', [$this->perso->id, $this->pro->id])->update(['opening_on' => '2026-01-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function category(string $name): ?int
    {
        return MoneyCategory::query()->where('name', $name)->value('id');
    }

    private function line(MoneyAccount $account, string $on, int $amount, string $label, ?string $category = null): void
    {
        MoneyTransaction::query()->create([
            'account_id' => $account->id, 'occurred_on' => $on, 'amount' => $amount, 'kind' => MoneyTransaction::kindFor($amount),
            'category_id' => $category ? $this->category($category) : null, 'label' => $label, 'source' => 'import',
        ]);
    }

    /** Virement entre deux comptes (deux lignes liées, jamais comptées comme gagné ou dépensé). */
    private function transfer(MoneyAccount $from, MoneyAccount $to, string $on, int $amount, string $label): void
    {
        $key = (string) Str::uuid();
        foreach ([[$from, -$amount], [$to, $amount]] as [$account, $signed]) {
            MoneyTransaction::query()->create(['account_id' => $account->id, 'occurred_on' => $on, 'amount' => $signed, 'kind' => 'transfer', 'label' => $label, 'transfer_key' => $key, 'source' => 'manual']);
        }
    }

    /** Un artisan : rentrées pro irrégulières, se verse 2 000 € par mois, crédit auto, envies un peu hautes. */
    private function artisanScenario(): void
    {
        $proIncome = ['2026-06' => 80000, '2026-07' => 700000, '2026-08' => 600000, '2026-09' => 150000, '2026-10' => 450000];
        foreach ($proIncome as $month => $income) {
            $this->line($this->pro, $month.'-10', $income, 'VIR CLIENT', 'Chantiers (paiements des devis)');
            $this->line($this->pro, $month.'-12', -250000, 'POINT P', 'Matériaux');
        }
        foreach (['2026-08', '2026-09', '2026-10'] as $month) {
            $this->transfer($this->pro, $this->perso, $month.'-01', 200000, 'Mon salaire');
            $this->line($this->perso, $month.'-05', -70000, 'LOYER', 'Logement (loyer, crédit)');
            $this->line($this->perso, $month.'-08', -40000, 'LECLERC', 'Courses');
            $this->line($this->perso, $month.'-15', -35000, 'RESTAURANTS', 'Restaurants, sorties');
            $this->line($this->perso, $month.'-20', -20000, 'CINEMA BOWLING', 'Loisirs, vacances');
            $this->line($this->perso, $month.'-22', -6000, 'NETFLIX SPOTIFY', 'Abonnements');
        }
        MoneyCredit::query()->create(['name' => 'Prêt auto <b>', 'principal' => 1500000, 'rate' => 590, 'months' => 48, 'monthly' => 35150, 'insurance' => 0, 'first_due_on' => '2026-03-05', 'account_id' => $this->perso->id]);
        MoneyRecurring::query()->create(['label' => 'Assurance habitation', 'amount' => -42000, 'account_id' => $this->perso->id, 'category_id' => $this->category('Assurances'), 'frequency' => 'annuel', 'next_on' => '2027-02-10', 'active' => true]);
        MoneyRecurring::query()->create(['label' => 'Box internet', 'amount' => -3999, 'account_id' => $this->perso->id, 'category_id' => $this->category('Téléphone, internet'), 'frequency' => 'mensuel', 'next_on' => '2026-12-03', 'active' => true]);
        app(Settings::class)->set(['devis.summary' => ['to_collect' => 340000, 'overdue_invoices' => 2, 'pending_quotes' => 1, 'pending_amount' => 120000]]);
        $this->line($this->perso, '2026-11-02', -8500, 'Vis et chevilles', 'Outillage');
        MoneyTransaction::query()->where('label', 'Vis et chevilles')->update(['claim' => 'a_rembourser']);
    }

    public function test_a_professional_review_of_an_artisan(): void
    {
        $this->artisanScenario();
        $report = app(MoneyAdvisorService::class)->report();
        $f = $report['figures'];
        $advice = $report['advice']->keyBy('key');

        // Les chiffres : 2 000 € versés par le pro, 1 710 € de dépenses perso par mois.
        $this->assertSame([3, 200000, 171000, 29000], [$report['months'], $f['inflow'], $f['spend'], $f['saved']]);
        $this->assertSame(35150, $f['credit_monthly']);

        // Épargne de précaution : 2 000 € = 1,2 mois sur 6 → urgent.
        $this->assertSame('danger', $advice['safety']['level']);
        $this->assertStringContainsString('1,2 mois', $advice['safety']['title']);
        // Rythme réaliste : les 290 € qui restent déjà chaque mois, objectif en 2 ans et 5 mois.
        $this->assertStringContainsString('2 ans et 5 mois', $advice['safety']['action']);
        $this->assertStringContainsString("290\u{00A0}€", html_entity_decode(strip_tags($advice['safety']['action'])));
        // Taux d'épargne 14,5 % : bien (point fort), mais rien d'automatique.
        $this->assertSame("Vous mettez 15\u{202F}% de côté", $report['strengths']->firstWhere('key', 'saving')['title']);
        $this->assertArrayNotHasKey('autosave', $advice->all()); // déjà dit par l'épargne de précaution
        // Endettement 18 % : raisonnable ; le crédit auto à 5,9 % est cher, à rembourser une fois l'épargne faite.
        $this->assertNotNull($report['strengths']->firstWhere('key', 'debt'));
        $this->assertSame('info', $advice['expensive_credit']['level']);
        $this->assertStringContainsString('Prêt auto &lt;b&gt;', $advice['expensive_credit']['title']);
        // Envies : 610 € sur 2 000 € = 31 % > 30 %.
        $this->assertSame("Les envies prennent 31\u{202F}% du budget", $advice['wants']['title']);
        // Rentrées pro de 800 € à 7 000 € : se verser un fixe.
        $this->assertStringContainsString('versez-vous un fixe', $advice['smoothing']['title']);
        $this->assertStringContainsString("1\u{202F}900\u{00A0}€", html_entity_decode(strip_tags($advice['smoothing']['text'])));
        // L'activité dégage 1 460 € par mois en moyenne, moins que les 1 710 € de dépenses perso.
        $this->assertSame('warning', $advice['pro_margin']['level']);
        $this->assertStringContainsString("1\u{202F}460\u{00A0}€", html_entity_decode(strip_tags($advice['pro_margin']['text'])));
        // Factures en retard, frais avancés, grosses échéances annuelles.
        $this->assertSame('danger', $advice['overdue']['level']);
        $this->assertSame('warning', $advice['claims']['level']);
        $this->assertArrayNotHasKey('yearly_bills', $advice->all()); // 420 €/an : sous le seuil

        // Plan d'action : les urgences d'abord (factures en retard avant l'épargne : plus gros montant).
        // puis l'activité qui ne couvre pas les dépenses perso (3 000 € par an d'écart).
        $this->assertSame(['overdue', 'safety', 'pro_margin'], $report['plan']->pluck('key')->all());
        // 1,2 mois d'épargne pour un artisan aux rentrées irrégulières : fragile, quoi qu'il en soit du reste.
        $this->assertSame(59, $report['score']);
        $this->assertSame('Situation fragile', $report['grade'][0]);

        // Page : montants floutables en mode discret, texte échappé, aucune réserve d'impôts.
        $page = $this->get(route('advisor'))->assertOk()
            ->assertSee('Votre plan d\'action', false)->assertSee('Pourquoi c\'est important', false)
            ->assertSee('<span class="m-amt">', false)->assertDontSee('<b>', false);
        // Pas de réserve URSSAF / impôts (Matt n'en veut pas).
        foreach ([...$report['advice'], ...$report['strengths']] as $item) {
            $this->assertDoesNotMatchRegularExpression('/urssaf|imp[ôo]t/i', $item['title'].$item['text'].$item['why'].$item['action'], $item['key']);
        }
        // Questionnaire pas encore rempli : le conseiller le propose.
        $this->get(route('advisor'))->assertSee('Une question pour vous')->assertSee('Tout remplir d\'un coup', false);
        $this->get(route('dashboard'))->assertOk()->assertSee('Votre conseiller')->assertSee('quelques questions');
    }

    /** @param array<string, mixed> $answers */
    private function answer(array $answers)
    {
        return $this->post(route('advisor.profile.store'), ['profile' => $answers]);
    }

    public function test_the_advisor_asks_questions_and_adapts_to_an_auto_entrepreneur(): void
    {
        $this->artisanScenario();
        $this->line($this->pro, '2026-11-05', 1200000, 'VIR CLIENT DUPONT', 'Chantiers (paiements des devis)');
        $this->get(route('advisor.profile'))->assertOk()->assertSee('Faisons connaissance')->assertSee('Vos mois creux')->assertSee('Auto-entrepreneur (micro-entreprise)');
        $this->answer(['status' => 'pilote'])->assertSessionHasErrors('profile.status');

        $this->answer([
            'status' => 'micro', 'activity' => 'services', 'vat' => 'franchise', 'income' => 'seasonal', 'low_months' => ['1', '2'],
            'pay' => 'when', 'household' => 'couple1', 'children' => '1', 'housing' => 'tenant', 'outside' => '3 000',
            'protection' => 'no', 'retirement' => 'none', 'projects' => ['home', 'vehicle'], 'risk' => 'prudent',
        ])->assertRedirect(route('advisor'))->assertSessionHas('status');

        $report = app(MoneyAdvisorService::class)->report();
        $advice = $report['advice']->keyBy('key');
        $all = $report['advice']->merge($report['strengths'])->keyBy('key');
        $plain = fn (string $html) => html_entity_decode(strip_tags($html));

        // Indépendant, un enfant, un seul revenu : 7 mois d'épargne visés ; les 3 000 € d'ailleurs comptent.
        $this->assertSame('Épargne de précaution : 2,9 mois sur 7', $advice['safety']['title']);
        $this->assertStringContainsString("dont 3\u{202F}000\u{00A0}€ hors de l'app", $plain($advice['safety']['text']));
        $this->assertStringContainsString('un de plus pour les enfants', $advice['safety']['text']);
        // Se verse de l'argent « quand il y en a » : le fixe devient une chose à faire.
        $this->assertSame('warning', $advice['smoothing']['level']);
        $this->assertStringContainsString('quand il y en a', $plain($advice['smoothing']['text']));
        // Mois creux (janvier, février) dans 2 mois : 3 420 € à avoir, l'épargne (5 000 €) les couvre.
        $this->assertSame('Vos mois creux sont couverts', $all['low_months']['title']);
        $this->assertStringContainsString('janvier et février', $all['low_months']['text']);
        // 31 800 € encaissés cette année : le seuil de franchise de TVA (37 500 €) approche.
        $this->assertSame('Vous approchez du seuil de TVA', $advice['vat']['title']);
        $this->assertStringContainsString("37\u{202F}500\u{00A0}€", $plain($advice['vat']['text']));
        // Pas de prévoyance, pas de retraite, un projet de logement.
        $this->assertSame('warning', $advice['protection']['level']);
        $this->assertStringContainsString('Votre foyer compte sur vos rentrées', $advice['protection']['text']);
        $this->assertStringContainsString('En micro-entreprise, vos droits à la retraite', $advice['retirement']['text']);
        $this->assertStringContainsString('fonds en euros', $advice['retirement']['action']); // prudent
        $this->assertStringContainsString("environ 349\u{00A0}€", $plain($advice['project_home']['text'])); // 35 % de 2 000 € − 351,50 €
        $this->assertStringContainsString('2 à 3 ans d\'activité', $advice['project_home']['text']);
        $this->assertStringContainsString('changer de camion ou de voiture, acheter un logement', $advice['project_goals']['text']);

        // Sans l'épargne d'ailleurs, les mois creux ne sont plus couverts : 710 € par mois d'ici là.
        app(AdvisorProfile::class)->save(['outside' => 0] + app(AdvisorProfile::class)->answers());
        $low = app(MoneyAdvisorService::class)->report()['advice']->firstWhere('key', 'low_months');
        $this->assertSame("Mois creux dans 2 mois : prévoyez 3\u{202F}420\u{00A0}€", $plain($low['title']));
        $this->assertStringContainsString("710\u{00A0}€", $plain($low['action']));

        $this->get(route('advisor'))->assertOk()->assertDontSee('Tout remplir d\'un coup', false)
            ->assertSee('Ce que je sais de vous')->assertSee('Auto-entrepreneur (micro-entreprise)')->assertSee('Mois creux : janvier et février');
        $this->get(route('advisor.profile'))->assertOk()->assertSee('value="micro" checked', false);
        $this->get(route('dashboard'))->assertSee('À faire');
    }

    public function test_micro_entrepreneur_thresholds_and_dedicated_account(): void
    {
        foreach (['2025-03-10' => 2000000, '2025-09-10' => 2000000, '2026-02-10' => 2400000, '2026-06-10' => 1000000] as $on => $amount) {
            $this->line($this->perso, $on, $amount, 'VIR CLIENT', 'Chantiers (paiements des devis)');
        }
        MoneyTransaction::query()->update(['scope' => 'pro']);
        $this->line($this->perso, '2026-10-05', -150000, 'COURSES', 'Courses');
        $this->answer(['status' => 'micro', 'activity' => 'services', 'vat' => 'unknown', 'pay' => 'same']);

        $advice = app(MoneyAdvisorService::class)->report()['advice']->keyBy('key');
        // 40 000 € encaissés en 2025 : plus de franchise de TVA en 2026.
        $this->assertSame('TVA : la franchise ne s\'applique plus en 2026', $advice['vat']['title']);
        // Plus de 10 000 € deux années de suite, perso et pro mélangés : compte dédié obligatoire.
        $this->assertSame('Compte bancaire dédié obligatoire', $advice['dedicated_account']['title']);
        $this->assertArrayNotHasKey('separate', $advice->all());
        // 34 000 € cette année : sous 80 % du plafond de 83 600 €, rien à signaler.
        $this->assertArrayNotHasKey('micro_ceiling', $advice->all());
    }

    public function test_a_healthy_situation_has_strengths_and_nothing_urgent(): void
    {
        $this->livret->update(['opening_balance' => 1500000]);
        foreach (['2026-08', '2026-09', '2026-10'] as $month) {
            $this->line($this->perso, $month.'-01', 300000, 'SALAIRE', 'Salaire / rémunération');
            $this->line($this->perso, $month.'-05', -90000, 'LOYER', 'Logement (loyer, crédit)');
            $this->line($this->perso, $month.'-08', -50000, 'COURSES', 'Courses');
            $this->line($this->perso, $month.'-15', -20000, 'RESTAURANT', 'Restaurants, sorties');
        }
        MoneyRecurring::query()->create(['label' => 'Épargne', 'amount' => 50000, 'account_id' => $this->perso->id, 'to_account_id' => $this->livret->id, 'frequency' => 'mensuel', 'next_on' => '2026-12-02', 'active' => true]);

        $report = app(MoneyAdvisorService::class)->report();
        $this->assertSame([], $report['advice']->whereIn('level', ['danger', 'warning'])->pluck('key')->all());
        $this->assertGreaterThanOrEqual(80, $report['score']);
        $this->assertSame('Très bonne santé financière', $report['grade'][0]);
        $this->assertEqualsCanonicalizing(['safety', 'saving', 'debt', 'cashflow'], $report['strengths']->pluck('key')->all());
        // 15 000 € sur le livret, épargne faite : penser à la retraite.
        $this->assertTrue($report['advice']->contains('key', 'retirement'));
    }

    public function test_an_overdraft_ahead_is_urgent(): void
    {
        foreach (['2026-09', '2026-10'] as $month) {
            $this->line($this->perso, $month.'-01', 150000, 'SALAIRE', 'Salaire / rémunération');
            $this->line($this->perso, $month.'-05', -140000, 'DEPENSES', 'Courses');
        }
        // Solde perso : 1 500 + 2 × 100 = 1 700 € ; un loyer de 1 900 € le 5 décembre.
        MoneyRecurring::query()->create(['label' => 'Loyer', 'amount' => -190000, 'account_id' => $this->perso->id, 'frequency' => 'mensuel', 'next_on' => '2026-12-05', 'active' => true]);

        $overdraft = app(MoneyAdvisorService::class)->report()['advice']->firstWhere('key', 'overdraft_'.$this->perso->id);
        $this->assertSame('danger', $overdraft['level']);
        $this->assertSame('« Compte perso » à découvert le 05/12', $overdraft['title']);
        $this->assertStringContainsString('après « Loyer »', $overdraft['text']);
    }

    public function test_without_figures_the_advisor_asks_for_statements(): void
    {
        MoneyAccount::query()->update(['opening_balance' => 0]);
        $report = app(MoneyAdvisorService::class)->report();
        $this->assertFalse($report['enough']);
        $this->assertSame('start', $report['plan']->first()['key']);
        $this->get(route('advisor'))->assertOk()->assertSee('Pas encore assez de chiffres');
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Votre conseiller');
    }

    public function test_categories_are_sorted_into_needs_and_wants(): void
    {
        $this->assertSame('needs', MoneyAdvisorService::kindOf('Énergie, eau'));
        $this->assertSame('wants', MoneyAdvisorService::kindOf('Cadeaux'));
        $this->assertSame('needs', MoneyAdvisorService::kindOf('Frais bancaires'));
        $this->assertSame('wants', MoneyAdvisorService::kindOf('Abonnements'));
        $this->assertSame('other', MoneyAdvisorService::kindOf('Autres dépenses'));
    }

    /** Deux relevés importés : la paie sort du compte pro et arrive sur le perso, sans lien entre les deux. */
    private function importedStatements(): void
    {
        foreach (['2026-08', '2026-09', '2026-10'] as $month) {
            $this->line($this->pro, $month.'-05', 500000, 'VIR CLIENT', 'Chantiers (paiements des devis)');
            $this->line($this->pro, $month.'-08', -150000, 'POINT P', 'Matériaux');
            $this->line($this->pro, $month.'-10', -250000, 'VIR SEPA M VIOLET');
            $this->line($this->perso, $month.'-12', 250000, 'VIR RECU MATT COUVERTURE');
            $this->line($this->perso, $month.'-15', -200000, 'LOYER ET COURSES', 'Courses');
        }
    }

    /** Plus tard : l'app s'est verrouillée entre-temps. */
    private function on(string $date): void
    {
        Carbon::setTestNow($date);
        $this->post(route('unlock.store'), ['code' => '482913']);
    }

    private function question(): ?array
    {
        return $this->get(route('advisor'))->assertOk()->viewData('questions')->first();
    }

    public function test_transfers_between_own_accounts_are_spotted_then_confirmed(): void
    {
        $this->importedStatements();
        $report = app(MoneyAdvisorService::class)->report();
        // La paie n'est ni une dépense pro, ni un revenu de plus : 5 000 − 1 500 côté pro, 2 500 reçus côté perso.
        $f = $report['figures'];
        $this->assertSame([250000, 200000, 500000, 150000], [$f['inflow'], $f['spend'], $f['pro_income'], $f['pro_expense']]);
        $this->assertFalse($report['advice']->contains('key', 'pro_margin'));

        $question = $this->question();
        $this->assertSame('transfer:'.$this->pro->id.'_'.$this->perso->id, $question['key']);
        $this->assertStringContainsString('Ces 3 opérations sont-elles vos virements de « Compte pro » vers « Compte perso » ?', $question['title']);
        $this->post(route('advisor.answer'), ['question' => $question['key'], 'answer' => 'yes'])->assertRedirect()->assertSessionHas('status');

        // Partout dans l'app, ce sont maintenant des virements (liés deux à deux).
        $transfers = MoneyTransaction::query()->where('kind', 'transfer')->get();
        $this->assertCount(6, $transfers);
        $this->assertTrue($transfers->groupBy('transfer_key')->every(fn ($pair) => $pair->count() === 2 && $pair->sum('amount') === 0));
        $after = app(MoneyAdvisorService::class)->report()['figures'];
        $this->assertSame([250000, 150000], [$after['inflow'], $after['pro_expense']]);
        $this->assertStringStartsNotWith('transfer:', $this->question()['key']);
    }

    public function test_refused_transfers_count_as_real_operations(): void
    {
        $this->importedStatements();
        $this->post(route('advisor.answer'), ['question' => $this->question()['key'], 'answer' => 'no']);
        $this->assertSame(0, MoneyTransaction::query()->where('kind', 'transfer')->count());
        $this->assertSame(400000, app(MoneyAdvisorService::class)->report()['figures']['pro_expense']);
        $this->assertStringStartsNotWith('transfer:', $this->question()['key']);
    }

    public function test_a_mixed_account_feeds_the_household(): void
    {
        $this->pro->delete();
        $this->perso->update(['mixed' => true]);
        foreach (['2026-08', '2026-09', '2026-10'] as $month) {
            $this->line($this->perso, $month.'-05', 500000, 'VIR CLIENT', 'Chantiers (paiements des devis)');
            $this->line($this->perso, $month.'-08', -150000, 'POINT P', 'Matériaux');
        }
        MoneyTransaction::query()->update(['scope' => 'pro']);
        foreach (['2026-08', '2026-09', '2026-10'] as $month) {
            $this->line($this->perso, $month.'-15', -200000, 'COURSES', 'Courses');
        }
        $report = app(MoneyAdvisorService::class)->report();
        $this->assertSame(350000, $report['figures']['inflow']); // 5 000 − 1 500 laissés par l'activité
        $this->assertNull($report['figures']['pro_cash']);
        $this->assertNull($report['pay']);
        $this->assertEmpty($report['advice']->whereIn('key', ['pro_cash', 'pro_margin'])->all());
        $this->assertNotSame('Aucune rentrée perso enregistrée', $report['advice']->firstWhere('key', 'saving')['title'] ?? null);
    }

    public function test_an_unusual_expense_can_be_set_aside_and_counted_again(): void
    {
        $this->importedStatements();
        $this->post(route('advisor.answer'), ['question' => $this->question()['key'], 'answer' => 'yes']);
        $this->line($this->perso, '2026-10-20', -129000, 'CB BUT <MEUBLES>', 'Shopping, vêtements');
        $this->assertSame(243000, app(MoneyAdvisorService::class)->report()['figures']['spend']);

        $question = $this->question();
        $this->assertStringContainsString('« CB BUT &lt;MEUBLES&gt; »', $question['title']);
        $this->post(route('advisor.answer'), ['question' => $question['key'], 'answer' => 'once']);
        $this->assertSame(200000, app(MoneyAdvisorService::class)->report()['figures']['spend']);
        $this->get(route('advisor'))->assertSee('1 opération exceptionnelle mise à part')->assertDontSee('<MEUBLES>', false);

        // Recomptée : plus de question à son sujet.
        $this->post(route('advisor.count'), ['operation' => explode(':', $question['key'])[1]]);
        $this->assertSame(243000, app(MoneyAdvisorService::class)->report()['figures']['spend']);
        $this->assertStringStartsWith('profile:', $this->question()['key']);
    }

    public function test_profile_questions_come_one_at_a_time(): void
    {
        $this->assertSame('profile:status', $this->question()['key']);
        $this->post(route('advisor.answer'), ['question' => 'profile:status', 'answer' => 'pilote'])->assertSessionHas('status', 'Cette question n\'est plus d\'actualité.');
        $this->post(route('advisor.answer'), ['question' => 'profile:status', 'answer' => 'salarie']);
        $keys = $this->get(route('advisor'))->viewData('questions')->pluck('key');
        $this->assertSame('profile:income', $keys[0]);
        $this->assertNotContains('profile:vat', $keys); // seulement pour un auto-entrepreneur

        $this->post(route('advisor.answer'), ['question' => 'profile:income', 'answer' => 'skip']);
        $this->assertSame('profile:pay', $this->question()['key']);
        $this->on('2026-12-20 10:00');
        $this->assertSame('profile:income', $this->question()['key']); // reposée un mois plus tard
        $this->post(route('advisor.answer'), ['question' => 'profile:children', 'answer' => '0']);
        $this->assertSame('0', app(AdvisorProfile::class)->get('children'));
    }

    public function test_advice_is_followed_up(): void
    {
        $this->artisanScenario();
        $shown = fn () => app(MoneyAdvisorService::class)->report()['advice']->pluck('key');
        $this->post(route('advisor.follow'), ['advice' => 'wants', 'state' => 'done'])->assertSessionHas('status');
        $this->post(route('advisor.follow'), ['advice' => 'safety', 'state' => 'later']);
        $this->assertNotContains('wants', $shown());
        $this->get(route('advisor'))->assertSee('2 conseils faits ou remis à plus tard');

        // Une urgence revient après une semaine, le reste après un mois, avec un rappel.
        $this->on('2026-11-23 10:00');
        $this->assertContains('safety', $shown());
        $this->assertNotContains('wants', $shown());
        $this->post(route('advisor.follow'), ['advice' => 'wants', 'state' => 'show']);
        $this->assertContains('wants', $shown());
        $this->post(route('advisor.follow'), ['advice' => 'claims', 'state' => 'done']);
        $this->on('2026-12-28 10:00');
        $this->get(route('advisor'))->assertSee('Vous l\'aviez noté comme fait le 23/11', false);
    }

    public function test_how_much_to_pay_yourself_and_the_score_history(): void
    {
        $this->importedStatements();
        $this->get(route('advisor'))->assertOk()->assertSee('Combien vous verser ce mois-ci');
        // 6 000 € sur le compte pro, 1 500 € à garder ; fixe : 2 000 € + 10 % = 2 200 €.
        $pay = app(MoneyAdvisorService::class)->report()['pay'];
        $this->assertSame([600000, 150000, 450000, 220000, 0, 220000, 2], [$pay['cash'], $pay['keep'], $pay['available'], $pay['target'], $pay['paid'], $pay['amount'], $pay['months']]);

        // Déjà versé 1 000 € : il reste 1 200 €. Puis un gros achat pro : plus que 300 € sans entamer l'avance.
        $this->transfer($this->pro, $this->perso, '2026-11-03', 100000, 'Paie');
        $this->assertSame(120000, app(MoneyAdvisorService::class)->report()['pay']['amount']);
        $this->line($this->pro, '2026-11-10', -320000, 'ECHAFAUDAGE', 'Outillage');
        $this->assertSame(30000, app(MoneyAdvisorService::class)->report()['pay']['amount']);

        app(AdvisorMemory::class)->put('scores', ['2026-10' => 40]);
        $this->get(route('advisor'))->assertSee('points depuis octobre');
    }
}
