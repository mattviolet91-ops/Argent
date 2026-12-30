@extends('layouts.app', ['title' => 'Comptes'])

@section('content')
    <div class="page-head"><div><h1>Comptes</h1></div></div>
    @include('_nav')

    <div class="action-bar"><a class="btn" href="{{ route('accounts.index', ['ajouter' => 1]) }}#ajouter"><x-icon name="plus" /> Ajouter un compte</a>
        <a class="btn btn-secondary" href="{{ route('banks.index') }}"><x-icon name="bank" /> {{ $live->isEmpty() ? 'Relier ma banque' : 'Banques en direct' }}</a></div>

    <div class="grid money-kpis">
        <div class="card kpi"><span class="label">Patrimoine net</span><span class="value"><x-money-amount :value="$totals['all']" /></span><span class="delta">Perso <x-money-amount :value="$totals['perso']" /> · Pro <x-money-amount :value="$totals['pro']" /></span></div>
        <div class="card kpi"><span class="label">Disponible</span><span class="value"><x-money-amount :value="$totals['courant']" /></span><span class="delta">comptes courants, espèces</span></div>
        <div class="card kpi"><span class="label">Épargne et placements</span><span class="value m-pos"><x-money-amount :value="$totals['epargne']" /></span></div>
        <div class="card kpi"><span class="label">Reste à rembourser</span><span class="value m-neg"><x-money-amount :value="-$totals['dette']" /></span><span class="delta">crédits, cartes à débit différé</span></div>
    </div>

    @foreach ($groups as $group)
        <section class="section">
        <div class="section-head"><h2>{{ $group['label'] }}</h2><strong><x-money-amount :value="$group['accounts']->sum('current_balance')" /></strong></div>
        <ul class="list">
            @foreach ($group['accounts'] as $account)
                <li>
                    <a class="list-item" href="{{ route('accounts.show', $account) }}">
                        <span class="tx-icon" style="--c:{{ $account->color ?? '#8A99A6' }}" aria-hidden="true"><x-icon :name="$account->icon()" /></span>
                        <span class="list-main"><strong>{{ $account->name }}</strong><span class="muted small">{{ $account->kindLabel() }} · {{ $account->scopeLabel() }}</span>@if ($live->has($account->id))<span class="live-badge small">En direct{{ $live[$account->id]->last_synced_at ? ' · '.\App\Http\Controllers\BankController::shortWhen($live[$account->id]->last_synced_at) : '' }}</span>@endif</span>
                        <span class="list-meta"><strong><x-money-amount :value="$account->current_balance" /></strong>@if ($account->isDebt())<span class="small muted">à rembourser</span>@endif</span>
                    </a>
                </li>
            @endforeach
        </ul>
        </section>
    @endforeach

    <details class="card" id="ajouter" @if ($errors->any() || request()->boolean('ajouter')) open @endif>
        <summary class="row-add"><x-icon name="plus-circle" /> <span>Ajouter un compte <small>Livret, assurance-vie, bourse, crypto, crédit, espèces…</small></span></summary>
        <form method="POST" action="{{ route('accounts.store') }}" style="margin-top:1rem">
            @csrf
            @if (old('retour', request('retour')) === 'releve')
                <input type="hidden" name="retour" value="releve">
            @endif
            @include('accounts._fields', ['account' => null])
            <div class="form-actions"><button class="btn" type="submit">Ajouter le compte</button></div>
        </form>
    </details>

    @if ($archived->isNotEmpty())
        <section class="section">
            <div class="section-head"><h2>Comptes archivés</h2></div>
            <div class="card">
                <ul class="stat-list">
                    @foreach ($archived as $account)
                        <li><a href="{{ route('accounts.show', $account) }}">{{ $account->name }}</a><strong><x-money-amount :value="$account->current_balance" /></strong></li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif
@endsection
