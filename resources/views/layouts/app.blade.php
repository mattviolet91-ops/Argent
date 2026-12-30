@extends('layouts.base')

{{-- Gabarit des pages de l'app (après connexion et code Argent). $back : page précédente (fiches de détail). --}}
@php
    $sections = \App\Support\Nav::sections();
    $unlocked = request()->routeIs(...\App\Support\Nav::patterns());
@endphp

@section('body')
<div class="app" @if ($unlocked) data-money-root data-lock-seconds="{{ app(\App\Services\MoneyLockService::class)->lockMinutes() * 60 }}" data-lock-url="{{ route('unlock') }}" data-lock-post="{{ route('lock') }}" data-lock-on-leave="{{ app(\App\Services\MoneyLockService::class)->locksOnLeave() ? '1' : '0' }}" @endif>
    @if ($unlocked)
        <nav class="sidebar" aria-label="Navigation principale">
            <a class="brand" href="{{ route('dashboard') }}"><img src="{{ asset('icons/icon-192.png') }}" alt="" width="36" height="36"> Argent</a>
            <button class="btn" type="button" data-open-sheet="money-add"><x-icon name="plus" /> Ajouter</button>
            <button class="nav-link" type="button" data-open-sheet="sheet-search"><x-icon name="search" /> Rechercher</button>
            @foreach ($sections as $section => $items)
                <span class="nav-section">{{ $section }}</span>
                @foreach ($items as [$route, $label, $icon, $pattern])
                    <a class="nav-link {{ request()->routeIs($pattern) ? 'is-active' : '' }}" href="{{ route($route) }}" @if (request()->routeIs($pattern)) aria-current="page" @endif><x-icon :name="$icon" /> {{ $label }}</a>
                @endforeach
            @endforeach
            <span class="nav-sep"></span>
            <form method="POST" action="{{ route('logout') }}">@csrf<button class="nav-link" type="submit"><x-icon name="logout" /> Se déconnecter</button></form>
        </nav>
    @endif

    <main class="main">
        @if ($unlocked)
            {{-- Boutons en verre, toujours sous le doigt ; le titre y apparaît quand le grand titre est sorti de l'écran. --}}
            <header class="page-bar" data-page-bar>
                @isset($back)<a class="glass-btn" href="{{ $back }}" title="Retour"><x-icon name="chevron-left" /><span class="visually-hidden">Retour</span></a>@endisset
                <span class="page-bar-title" aria-hidden="true">{{ $title ?? 'Argent' }}</span>
                <button class="glass-btn" type="button" data-money-discreet title="Mode discret : flouter les montants" aria-pressed="false"><x-icon name="eye" class="icon when-off" /><x-icon name="eye-off" class="icon when-on" /><span class="visually-hidden">Mode discret</span></button>
                <form method="POST" action="{{ route('lock') }}">
                    @csrf
                    <button class="glass-btn" type="submit" title="Verrouiller"><x-icon name="lock" /><span class="visually-hidden">Verrouiller</span></button>
                </form>
                <button class="add-btn" type="button" data-open-sheet="money-add" title="Ajouter un mouvement"><x-icon name="plus" /><span class="visually-hidden">Ajouter</span></button>
            </header>
        @endif
        <div class="container">
            @if (session('status'))
                <div class="alert alert-success" role="status">{{ session('status') }}</div>
            @endif
            {{-- Page d'import : l'explication est déjà sous le champ du fichier. --}}
            @if ($errors->any() && ! $errors->hasAny(['type', 'amount', 'account_id', 'to_account_id', 'category_id', 'label', 'occurred_on', 'notes']) && ! (request()->routeIs('import.create') && $errors->has('file')))
                <div class="alert alert-error" role="alert">{{ $errors->first() }}</div>
            @endif
            @yield('content')
        </div>
    </main>

    @if ($unlocked)
        {{-- Barre d'onglets en verre : 4 onglets pour naviguer, la recherche à part. --}}
        <nav class="tab-bar" aria-label="Onglets">
            <div class="tab-group">
                @foreach ([['dashboard', 'Résumé', 'tab-home', 'dashboard'], ['transactions.index', 'Mouvements', 'tab-moves', 'transactions.*'], ['goals.index', 'Objectifs', 'tab-goals', 'goals.*']] as [$route, $label, $icon, $pattern])
                    <a href="{{ route($route) }}" class="{{ request()->routeIs($pattern) ? 'is-active' : '' }}" @if (request()->routeIs($pattern)) aria-current="page" @endif><x-icon :name="$icon" /> {{ $label }}</a>
                @endforeach
                <button type="button" data-open-sheet="sheet-more" class="{{ request()->routeIs(...\App\Support\Nav::morePatterns()) ? 'is-active' : '' }}"><x-icon name="tab-more" /> Plus</button>
            </div>
            <button class="tab-search" type="button" data-open-sheet="sheet-search"><x-icon name="search" /><span class="visually-hidden">Rechercher</span></button>
        </nav>

        <dialog class="sheet" id="sheet-more" aria-labelledby="sheet-more-title">
            <div class="sheet-head">
                <button class="sheet-btn" type="button" data-close-sheet>Fermer</button>
                <h2 id="sheet-more-title">Menu</h2>
            </div>
            @foreach ($sections as $section => $items)
                <h3 class="sheet-section">{{ $section }}</h3>
                <div class="sheet-grid">
                    @foreach ($items as [$route, $label, $icon, $pattern])
                        <a class="sheet-item {{ request()->routeIs($pattern) ? 'is-active' : '' }}" href="{{ route($route) }}"><x-icon :name="$icon" /> {{ $label }}</a>
                    @endforeach
                </div>
            @endforeach
            <div class="sheet-footer">
                <form method="POST" action="{{ route('lock') }}">@csrf<button class="btn btn-secondary" type="submit"><x-icon name="lock" /> Verrouiller</button></form>
                <form method="POST" action="{{ route('logout') }}">@csrf<button class="btn btn-secondary" type="submit"><x-icon name="logout" /> Se déconnecter</button></form>
            </div>
        </dialog>

        {{-- Recherche : un mouvement (tous, sans limite de date) ou une page de l'app. --}}
        <dialog class="sheet sheet-tall" id="sheet-search" aria-labelledby="sheet-search-title" data-search>
            <div class="sheet-head">
                <button class="sheet-btn" type="button" data-close-sheet>Annuler</button>
                <h2 id="sheet-search-title">Rechercher</h2>
                <button class="sheet-btn is-main" type="submit" form="search-form">Chercher</button>
            </div>
            <form method="GET" action="{{ route('transactions.index') }}" id="search-form" role="search">
                <input type="hidden" name="periode" value="tout">
                <label class="search-field"><x-icon name="search" /><span class="visually-hidden">Rechercher</span>
                    <input type="search" name="q" placeholder="Magasin, client, note, page…" autocomplete="off" enterkeyhint="search" data-search-input></label>
            </form>
            <p class="small muted">« Chercher » trouve les mouvements. Les pages de l'app se trient en dessous.</p>
            <ul class="list" data-search-pages>
                @foreach (\App\Support\Nav::all() as [$route, $label, $icon, $pattern])
                    <li data-search-item="{{ $label }}"><a class="list-item" href="{{ route($route) }}"><span class="tx-icon" aria-hidden="true"><x-icon :name="$icon" /></span><span class="list-main"><strong>{{ $label }}</strong></span><x-icon name="chevron-right" class="icon chevron" /></a></li>
                @endforeach
            </ul>
        </dialog>

        @include('_quick-add', ['accountOptions' => $quickAccounts, 'categoryOptions' => $quickCategories, 'tagNames' => $quickTags, 'scope' => session('argent.scope', 'all'), 'defaultAccount' => request()->integer('compte') ?: null])
        <script src="{{ asset('js/money.js') }}?v={{ filemtime(public_path('js/money.js')) }}" defer></script>
        <script src="{{ asset('js/files.js') }}?v={{ filemtime(public_path('js/files.js')) }}" defer></script>
        <script src="{{ asset('js/charts.js') }}?v={{ filemtime(public_path('js/charts.js')) }}" defer></script>
        {{-- Mode hors ligne : clé de cet appareil (seulement app déverrouillée), pour garder le résumé à jour. --}}
        <div hidden data-offline-app data-refresh="{{ session('offline_refresh') ? '1' : '0' }}" data-key="{{ \App\Http\Controllers\OfflineController::key(request()) }}" data-version="{{ app(\App\Services\MoneyLockService::class)->codeVersion() }}"
            data-data-url="{{ route('offline.data') }}" data-sync-url="{{ route('offline.sync') }}" data-settings-url="{{ route('settings') }}"></div>
        <script src="{{ asset('js/offline.js') }}?v={{ filemtime(public_path('js/offline.js')) }}" defer></script>
    @endif
</div>
@endsection
