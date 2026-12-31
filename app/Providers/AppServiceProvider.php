<?php

namespace App\Providers;

use App\Models\MoneyAccount;
use App\Models\MoneyCategory;
use App\Models\MoneyTag;
use App\Services\Settings;
use App\Support\SqliteConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Une seule lecture des réglages, partagée : un service n'écrase pas ce qu'un autre vient d'écrire.
        $this->app->singleton(Settings::class);

        // Deux écritures au même instant : la seconde attend, au lieu d'afficher une erreur.
        Connection::resolverFor('sqlite', fn ($pdo, $database, $prefix, $config) => new SqliteConnection($pdo, $database, $prefix, $config));
    }

    public function boot(): void
    {
        // Ajout rapide (bouton « + ») présent sur toutes les pages de l'app.
        View::composer('layouts.app', function ($view) {
            $view->with([
                'quickAccounts' => auth()->check() ? MoneyAccount::query()->active()->ordered()->get() : collect(),
                'quickCategories' => auth()->check() ? MoneyCategory::query()->active()->ordered()->get() : collect(),
                'quickTags' => auth()->check() ? MoneyTag::query()->whereNull('archived_at')->orderBy('name')->pluck('name') : collect(),
            ]);
        });
    }
}
