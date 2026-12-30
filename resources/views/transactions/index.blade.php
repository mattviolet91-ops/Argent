@extends('layouts.app', ['title' => 'Mouvements'])

@php
    $periods = ['semaine' => 'Semaine', 'mois' => 'Mois', 'annee' => 'Année', 'tout' => 'Tout'];
    $byDay = $transactions->getCollection()->groupBy(fn ($t) => $t->occurred_on->toDateString());
@endphp

@section('content')
    <div class="page-head"><div><h1>Mouvements</h1></div></div>
    @include('_nav')
    <div class="filter-bar">
        @include('_scope')
        @include('_period')
    </div>

    @php $filtered = $filters['q'] || $filters['compte'] || $filters['categorie'] !== '' || $filters['type'] !== '' || $filters['projet']; @endphp
    <details class="card money-filters" @if ($filtered) open @endif>
    <summary>Filtrer, rechercher{{ $filtered ? ' (filtre actif)' : '' }}</summary>
    <form method="GET" action="{{ route('transactions.index') }}" class="filters">
        <input type="hidden" name="periode" value="{{ $period }}">
        @if ($period === 'perso')<input type="hidden" name="du" value="{{ $from->toDateString() }}"><input type="hidden" name="au" value="{{ $to->toDateString() }}">@endif
        <div class="form-grid cols-2">
            <div class="field"><label for="q">Rechercher</label><input id="q" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Libellé, note…"></div>
            <div class="field">
                <label for="compte">Compte</label>
                <select id="compte" name="compte">
                    <option value="">Tous</option>
                    @foreach ($allAccounts as $account)
                        <option value="{{ $account->id }}" @selected($filters['compte'] === $account->id)>{{ $account->name }}{{ $account->archived_at ? ' (archivé)' : '' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="categorie">Catégorie</label>
                <select id="categorie" name="categorie">
                    <option value="">Toutes</option>
                    <option value="aucune" @selected($filters['categorie'] === 'aucune')>Sans catégorie</option>
                    @foreach ($categoryOptions as $category)
                        <option value="{{ $category->id }}" @selected($filters['categorie'] === (string) $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="type">Type</label>
                <select id="type" name="type">
                    <option value="">Tous</option>
                    @foreach (\App\Http\Controllers\TransactionController::TYPES as $key => $label)
                        <option value="{{ $key }}" @selected($filters['type'] === $key)>{{ $label }}</option>
                    @endforeach
                    <option value="note-de-frais" @selected($filters['type'] === 'note-de-frais')>Notes de frais</option>
                    <option value="a-classer" @selected($filters['type'] === 'a-classer')>À classer (perso / pro)</option>
                </select>
            </div>
            @if ($tagOptions->isNotEmpty())
                <div class="field">
                    <label for="projet">Chantier / projet</label>
                    <select id="projet" name="projet">
                        <option value="">Tous</option>
                        @foreach ($tagOptions as $tagOption)
                            <option value="{{ $tagOption->id }}" @selected($filters['projet'] === $tagOption->id)>{{ $tagOption->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
        </div>
        <div class="form-actions" style="margin-top:.75rem">
            <button class="btn btn-secondary" type="submit">Filtrer</button>
            @if ($filtered)<a class="btn btn-secondary" href="{{ route('transactions.index', ['periode' => $period]) }}">Effacer</a>@endif
        </div>
    </form>
    </details>
    <div class="action-bar">
        <a class="btn btn-secondary btn-sm" href="{{ route('import.create') }}"><x-icon name="upload" /> Importer un relevé</a>
        @if ($toClassify)<a class="btn btn-sm" href="{{ route('transactions.classify') }}"><x-icon name="check" /> Classer perso / pro ({{ $toClassify }})</a>@endif
        <a class="btn btn-secondary btn-sm" href="{{ route('export') }}"><x-icon name="file" /> Tout télécharger</a>
    </div>

    <div class="grid money-mini">
        <div class="card kpi"><span class="label">Entrées</span><span class="value m-pos"><x-money-amount :value="$income" /></span></div>
        <div class="card kpi"><span class="label">Sorties</span><span class="value m-neg"><x-money-amount :value="$expense" /></span></div>
        <div class="card kpi"><span class="label">Résultat</span><span class="value"><x-money-amount :value="$income - $expense" signed /></span></div>
    </div>

    @if ($transactions->isEmpty())
        <div class="card empty"><x-icon name="wallet" /><h2>Aucun mouvement</h2>
            <p>Rien sur cette période avec ces filtres.</p>
            <p><button class="btn" type="button" data-open-sheet="money-add"><x-icon name="plus" /> Ajouter</button></p>
        </div>
    @else
        @foreach ($byDay as $day => $items)
            <section class="section">
                <div class="section-head tx-day"><h2>{{ ucfirst(\Illuminate\Support\Carbon::parse($day)->locale('fr')->isoFormat('dddd D MMMM')) }}@if (! \Illuminate\Support\Carbon::parse($day)->isCurrentYear()) {{ substr($day, 0, 4) }}@endif</h2><x-money-amount :value="$items->reject(fn ($t) => $t->isTransfer())->sum('amount')" signed /></div>
                <ul class="list">
                @foreach ($items as $t)
                    <li>
                        <a class="list-item" href="{{ route('transactions.edit', $t) }}">
                            <span class="tx-icon" style="--c:{{ $t->isTransfer() ? 'var(--accent-strong)' : ($t->category?->color ?? '#B0BEC5') }}" aria-hidden="true">
                                @if ($t->isTransfer())<x-icon name="swap" />@elseif ($t->amount > 0)<x-icon name="arrow-down" />@else<x-icon name="arrow-up" />@endif
                            </span>
                            <span class="list-main">
                                <strong>{{ $t->label }}</strong>
                                <span class="muted small">{{ $t->category?->name ?? ($t->isTransfer() ? 'Virement' : 'Sans catégorie') }} · {{ $t->account?->name }}@if ($t->source !== 'manual') · {{ \App\Models\MoneyTransaction::SOURCES[$t->source] ?? '' }}@endif
                                    @if ($t->attachments_count) · <x-icon name="paperclip" class="icon icon-inline" /><span class="visually-hidden">justificatif</span>@endif
                                </span>
                                @php
                                    // Perso / pro affiché quand il diffère du compte, ou sur un compte mixte.
                                    $shownScope = ! $t->isTransfer() && ($t->account?->mixed || ($t->scope && $t->scope !== $t->account?->scope));
                                @endphp
                                @if ($t->tags->isNotEmpty() || $t->isClaim() || $shownScope)
                                    <span class="tx-tags">
                                        @if ($shownScope)
                                            @if ($t->scope)<span class="badge {{ $t->scope === 'pro' ? 'badge-info' : '' }}">{{ $t->scope === 'pro' ? 'Pro' : 'Perso' }}</span>@else<span class="badge badge-warning">À classer</span>@endif
                                        @endif
                                        @if ($t->isClaim())<span class="badge {{ $t->claim === 'rembourse' ? 'badge-success' : 'badge-warning' }}">{{ $t->claim === 'rembourse' ? 'Note de frais remboursée' : 'Note de frais' }}</span>@endif
                                        @foreach ($t->tags as $tagItem)<span class="tag-chip" style="background:{{ $tagItem->color }}">{{ $tagItem->name }}</span>@endforeach
                                    </span>
                                @endif
                            </span>
                            <span class="list-meta"><strong><x-money-amount :value="$t->amount" signed /></strong></span>
                        </a>
                    </li>
                @endforeach
                </ul>
            </section>
        @endforeach
        {{ $transactions->links('components.pagination') }}
    @endif

@endsection
