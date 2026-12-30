<?php

namespace Tests\Feature;

use App\Models\MoneyAccount;
use App\Models\MoneyAttachment;
use App\Models\MoneyCategory;
use App\Models\MoneyTransaction;
use App\Models\MoneyWidgetKey;
use App\Models\User;
use App\Services\BackupService;
use App\Services\Banks\QontoClient;
use App\Services\DevisClient;
use App\Services\MoneyLockService;
use App\Services\MoneySyncService;
use App\Services\PushService;
use App\Services\ResetService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/** Réglages → « Remettre l'app à zéro ». */
class ResetTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> */
    private array $fresh = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 10:00');
        $this->app->instance(PushService::class, Mockery::spy(PushService::class));
        $this->actingAs(User::factory()->create());
        $this->post(route('setup.store'), ['code' => '482913', 'code_confirmation' => '482913', 'perso_balance' => '2 000'])->assertSessionHasNoErrors();
        $this->fresh = $this->counts();
        $this->fill();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, int> lignes par table effacée */
    private function counts(): array
    {
        return collect(ResetService::TABLES)->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
    }

    /** Au moins une ligne dans chaque table, un fichier dans chaque dossier, et des réglages. */
    private function fill(): void
    {
        $account = MoneyAccount::query()->where('scope', 'perso')->sole();
        $category = $this->row('money_categories', ['name' => 'Ma catégorie', 'type' => 'expense', 'monthly_budget' => 5000]);
        $recurring = $this->row('money_recurrings', ['label' => 'Loyer', 'amount' => -50000, 'account_id' => $account->id, 'category_id' => $category, 'next_on' => '2027-01-05']);
        $transaction = MoneyTransaction::query()->create(['account_id' => $account->id, 'occurred_on' => '2026-12-01', 'amount' => -969000, 'kind' => 'expense', 'label' => 'AUCHAN', 'category_id' => $category, 'recurring_id' => $recurring, 'source' => 'import']);
        $this->post(route('attachments.store', $transaction), ['justificatif' => UploadedFile::fake()->image('ticket.jpg')])->assertSessionHasNoErrors();
        $this->row('money_bank_links', ['provider' => 'qonto', 'external_id' => 'compte-1', 'name' => 'Compte principal', 'account_id' => $account->id]);
        app(QontoClient::class)->configure(['login' => 'mon-entreprise-1234', 'secret' => 'cle-secrete']);
        $tag = $this->row('money_tags', ['name' => 'Dupont']);
        DB::table('money_tag_transaction')->insert(['tag_id' => $tag, 'transaction_id' => $transaction->id]);
        $person = $this->row('money_people', ['name' => 'Paul']);
        $this->row('money_loan_entries', ['person_id' => $person, 'amount' => 5000, 'occurred_on' => '2026-12-02', 'transaction_id' => $transaction->id]);
        $this->row('money_purchases', ['name' => 'Perceuse', 'purchased_on' => '2026-12-01', 'transaction_id' => $transaction->id]);
        $this->row('money_goals', ['name' => 'Camion', 'kind' => 'epargne', 'target' => 100000, 'account_id' => $account->id]);
        $this->row('money_rules', ['keyword' => 'auchan', 'category_id' => $category]);
        $this->row('money_scope_rules', ['keyword' => 'auchan', 'scope' => 'perso']);
        $this->row('money_weekly_reports', ['week_start' => '2026-12-21', 'data' => '{}']);
        $this->row('money_credits', ['name' => 'Camion', 'account_id' => $account->id, 'recurring_id' => $recurring]);
        MoneyWidgetKey::issue('iPhone', 'all', true);
        Storage::disk('local')->put('argent-factures/a.pdf', 'x');
        Storage::disk('local')->put('argent-imports/b.json', '{}');
        app(DevisClient::class)->configure('https://devis.example.com', 'mc_secret');
        app(Settings::class)->set([
            'advisor.memory' => ['used' => [1 => '2026-12-01']], 'advisor.profile' => ['goal' => 'x'], 'subscriptions.dismissed' => ['x'],
            'imports.openings' => [1 => ['balance' => 1]], 'alerts.sent' => ['x' => 1], 'alerts.reminders' => false, 'devis.summary' => ['to_collect' => 5],
        ]);
    }

    /** Ajoute une ligne en complétant les colonnes obligatoires. */
    private function row(string $table, array $row): int
    {
        $row += ['created_at' => now(), 'updated_at' => now()];
        foreach (Schema::getColumns($table) as $column) {
            if (! $column['nullable'] && $column['default'] === null && ! $column['auto_increment'] && ! isset($row[$column['name']])) {
                $row[$column['name']] = str_contains($column['type_name'], 'date') ? '2026-12-01' : 1;
            }
        }

        return DB::table($table)->insertGetId($row);
    }

    public function test_every_money_table_is_either_erased_or_kept_on_purpose(): void
    {
        $tables = array_values(array_filter(Schema::getTableListing(schemaQualified: false), fn ($table) => str_starts_with($table, 'money_')));
        $this->assertEqualsCanonicalizing($tables, [...ResetService::TABLES, ...ResetService::KEPT]);
        // Le remplissage du test touche bien chacune des tables.
        foreach (array_diff_key($this->counts(), ['money_accounts' => 1]) as $table => $count) {
            $this->assertGreaterThan($this->fresh[$table], $count, $table);
        }
        $this->assertNotEmpty(Storage::disk('local')->allFiles('argent-justificatifs'));
    }

    public function test_reset_erases_the_money_and_keeps_the_access(): void
    {
        $this->get(route('settings'))->assertOk()->assertSee('Remettre l\'app à zéro', false)->assertSee('mouvements (1), justificatifs et factures (1),');
        $oldAccounts = MoneyAccount::query()->pluck('id');
        $this->delete(route('settings.reset'), ['reset_code' => '482913', 'reset_keep_devis' => 1])->assertRedirect(route('accounts.index'))->assertSessionHas('status');

        $this->assertSame($this->fresh, $this->counts());
        $this->assertSame([0, 0], MoneyAccount::query()->pluck('opening_balance')->all());
        $this->assertSame(0, MoneyCategory::query()->where('name', 'Ma catégorie')->count());
        $this->assertNotNull(MoneyCategory::system('devis_payment'));
        // Un mouvement noté hors ligne avant la remise à zéro ne peut pas tomber sur un nouveau compte.
        $this->assertEmpty($oldAccounts->intersect(MoneyAccount::query()->pluck('id')));
        foreach (['argent-justificatifs', 'argent-factures', 'argent-imports'] as $folder) {
            $this->assertSame([], Storage::disk('local')->allFiles($folder));
        }
        $settings = app(Settings::class);
        foreach (['advisor.memory', 'advisor.profile', 'subscriptions.dismissed', 'imports.openings', 'alerts.sent', 'devis.summary', 'banks.qonto.secret'] as $key) {
            $this->assertNull($settings->get($key), $key);
        }

        // Accès, préférences et lien avec les devis gardés ; l'app reste ouverte.
        $this->assertTrue(app(MoneyLockService::class)->checkCode('482913'));
        $this->assertFalse($settings->get('alerts.reminders'));
        $this->assertSame(1, MoneyWidgetKey::query()->count());
        $this->assertTrue(app(DevisClient::class)->isConfigured());
        $this->assertSame('pro', app(MoneySyncService::class)->account()?->scope);
        $this->get(route('accounts.index'))->assertOk()->assertSee('data-refresh="1"', false);
        $this->get(route('accounts.index'))->assertOk()->assertSee('data-refresh="0"', false);
        foreach (['dashboard', 'transactions.index', 'advisor', 'import.create', 'settings', 'goals.index'] as $name) {
            $this->get(route($name))->assertOk();
        }

        // La sauvegarde faite juste avant contient les anciennes données.
        $backup = app(BackupService::class)->list()->sole();
        $this->assertStringContainsString('AUCHAN', Storage::disk('local')->get(BackupService::DIR.'/'.$backup['name']));
    }

    public function test_the_quote_app_can_be_unlinked_too(): void
    {
        $this->delete(route('settings.reset'), ['reset_code' => '482913'])->assertSessionHasNoErrors();
        $this->assertFalse(app(DevisClient::class)->isConfigured());
    }

    public function test_nothing_is_erased_with_a_wrong_code_or_without_a_backup(): void
    {
        $before = $this->counts();
        foreach (['', '000000'] as $code) {
            $this->delete(route('settings.reset'), ['reset_code' => $code])->assertRedirect(route('settings').'#remise-a-zero')->assertSessionHasErrors('reset_code');
        }
        $this->assertSame([$before, 0], [$this->counts(), app(BackupService::class)->list()->count()]);

        $this->mock(BackupService::class)->shouldReceive('create')->andThrow(new \RuntimeException('disque plein'));
        $this->delete(route('settings.reset'), ['reset_code' => '482913'])->assertSessionHasErrors('reset_code');
        $this->assertSame([$before, 1], [$this->counts(), MoneyAttachment::query()->count()]);

        $this->post(route('lock'));
        $this->delete(route('settings.reset'), ['reset_code' => '482913'])->assertRedirect(route('unlock'));
        $this->assertSame($before, $this->counts());
    }
}
