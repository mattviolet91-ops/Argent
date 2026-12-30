@extends('layouts.app', ['title' => 'Bilans'])

@php
    use App\Services\MoneyStatsService;
    $change = MoneyStatsService::change($yearTotals['net'], $previousYear['net']);
    $bestMonth = collect($months)->sortByDesc('net')->first();
@endphp

@section('content')
    <div class="page-head"><div><h1>Bilans</h1></div></div>
    @include('_nav')
    @include('_scope')

    <div class="chips" role="group" aria-label="Année">
        @for ($y = today()->year; $y >= today()->year - 3; $y--)
            <a class="chip {{ $year === $y ? 'is-active' : '' }}" href="{{ request()->fullUrlWithQuery(['annee' => $y, 'page' => null]) }}">{{ $y }}</a>
        @endfor
    </div>

    <div class="grid money-kpis">
        <div class="card kpi"><span class="label">Gagné en {{ $year }}</span><span class="value m-pos"><x-money-amount :value="$yearTotals['income']" /></span></div>
        <div class="card kpi"><span class="label">Dépensé en {{ $year }}</span><span class="value m-neg"><x-money-amount :value="$yearTotals['expense']" /></span></div>
        <div class="card kpi"><span class="label">Résultat {{ $year }}</span><span class="value"><x-money-amount :value="$yearTotals['net']" signed /></span>
            @if ($change !== null)<span class="delta {{ $change >= 0 ? 'is-good' : 'is-bad' }}">{{ $change >= 0 ? '▲ +' : '▼ ' }}{{ $change }} % vs {{ $year - 1 }} à la même date</span>@endif
        </div>
        <div class="card kpi"><span class="label">Cette semaine</span><span class="value"><x-money-amount :value="$currentWeek['net']" signed /></span><span class="delta">+<x-money-amount :value="$currentWeek['income']" /> / −<x-money-amount :value="$currentWeek['expense']" /></span></div>
    </div>

    <section class="section">
        <div class="section-head"><h2>Mois par mois</h2>@if ($bestMonth && $bestMonth['net'] > 0)<span class="small muted">Meilleur mois : {{ $bestMonth['month']->locale('fr')->isoFormat('MMMM') }}</span>@endif</div>
        <div class="card">
            @include('_bars', ['series' => $months])
            <div class="table-wrap" style="margin-top:1rem">
                <table class="table">
                    <thead><tr><th>Mois</th><th class="num">Gagné</th><th class="num">Dépensé</th><th class="num">Résultat</th><th class="num">Gardé</th>@if ($before->isNotEmpty())<th class="num">Dépensé vs {{ $year - 1 }}</th>@endif<th><span class="visually-hidden">PDF</span></th></tr></thead>
                    <tbody>
                        @foreach (array_reverse($months) as $m)
                            <tr>
                                <td><a href="{{ route('transactions.index', ['periode' => 'perso', 'du' => $m['month']->copy()->startOfMonth()->toDateString(), 'au' => $m['month']->copy()->endOfMonth()->toDateString()]) }}">{{ ucfirst($m['month']->locale('fr')->isoFormat('MMMM')) }}</a></td>
                                <td class="num"><x-money-amount :value="$m['income']" /></td>
                                <td class="num"><x-money-amount :value="$m['expense']" /></td>
                                <td class="num"><x-money-amount :value="$m['net']" signed /></td>
                                <td class="num muted">{{ $m['income'] > 0 ? (int) round($m['net'] * 100 / $m['income']).' %' : '—' }}</td>
                                @if ($before->isNotEmpty())
                                    @php $old = $before->get($m['month']->month); $yoy = $old ? MoneyStatsService::change($m['expense'], $old['expense']) : null; @endphp
                                    <td class="num {{ $yoy === null ? 'muted' : ($yoy > 0 ? 'm-neg' : 'm-pos') }}" title="{{ $old ? \App\Support\Money::plain($old['expense']).' en '.($year - 1) : '' }}">{{ $yoy === null ? '—' : ($yoy > 0 ? '+' : '').$yoy.' %' }}</td>
                                @endif
                                <td><a class="small" href="{{ route('reports.pdf', ['mois' => $m['month']->format('Y-m'), 'vue' => $scope]) }}" target="_blank" data-share-file title="Bilan PDF de {{ $m['month']->locale('fr')->isoFormat('MMMM') }}">PDF</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    @if ($categories->isNotEmpty())
        <section class="section">
            <div class="section-head"><h2>Plus grosses dépenses {{ $year }}</h2></div>
            <div class="card">
                <ul class="cat-list">
                    @foreach ($categories as $item)
                        <li>
                            <span class="swatch-dot" style="background:{{ $item['color'] }}"></span>
                            <span>{{ $item['name'] }}</span>
                            <strong><x-money-amount :value="$item['amount']" /></strong>
                            <span class="cat-bar" aria-hidden="true"><span style="width:{{ max(2, (int) round($item['amount'] * 100 / max(1, $categories->first()['amount']))) }}%;background:{{ $item['color'] }}"></span></span>
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif

    <form method="GET" action="{{ route('reports.pdf') }}" class="section" target="_blank" data-share-file>
        <div class="section-head"><h2>Bilan d'un mois en PDF</h2></div>
        <div class="card">
            <p class="small muted" style="margin-top:0">À garder, ou à envoyer au comptable : gagné, dépensé, catégories, budgets, chantiers, notes de frais, comptes en fin de mois.</p>
            <div class="form-grid cols-2">
                <div class="field">
                    <label for="pdf-mois">Mois</label>
                    <select id="pdf-mois" name="mois">
                        @for ($i = 0; $i < 24; $i++)
                            @php $option = today()->startOfMonth()->subMonthsNoOverflow($i); @endphp
                            <option value="{{ $option->format('Y-m') }}" @selected($i === (today()->day <= 10 ? 1 : 0))>{{ ucfirst($option->locale('fr')->isoFormat('MMMM YYYY')) }}</option>
                        @endfor
                    </select>
                </div>
                <div class="field">
                    <label for="pdf-vue">Comptes</label>
                    <select id="pdf-vue" name="vue">
                        @foreach (\App\Services\MoneyStatsService::SCOPES as $key => $label)
                            <option value="{{ $key }}" @selected($scope === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <label class="check" style="margin-top:.75rem"><input type="checkbox" name="detail" value="1"> <span>Avec la liste de tous les mouvements du mois</span></label>
            <div class="form-actions"><button class="btn" type="submit"><x-icon name="file" /> Bilan PDF</button></div>
        </div>
    </form>

    @include('_statement-pdf', ['accounts' => $statementAccounts])

    <section class="section">
        <div class="section-head"><h2>Bilans de chaque semaine</h2><span class="small muted">faits chaque lundi matin</span></div>
        <div class="card">
            @if ($weeks->isEmpty())
                <p class="muted" style="margin:0">Le premier bilan sera fait lundi prochain, après la mise à jour depuis les devis.</p>
            @else
                <ul class="stat-list">
                    @foreach ($weeks as $week)
                        <li>
                            <a href="{{ route('reports.show', $week) }}">Semaine du {{ $week->week_start->format('d/m') }} au {{ $week->week_start->copy()->addDays(6)->format('d/m/Y') }}</a>
                            <strong><x-money-amount :value="$week->data['all']['net'] ?? 0" signed /></strong>
                        </li>
                    @endforeach
                </ul>
                {{ $weeks->links('components.pagination') }}
            @endif
        </div>
    </section>
@endsection
