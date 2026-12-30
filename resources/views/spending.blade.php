@extends('layouts.app', ['title' => 'Où va l\'argent'])

@php
    use App\Http\Controllers\SpendingController;
    use App\Services\IncomeAdvisor;
    use App\Services\MoneySpendingService;
    use App\Support\Money;
    use Illuminate\Support\Carbon;
    $m = fn (int $cents) => '<span class="m-amt">'.e(Money::rounded($cents)).'</span>';
    $range = fn ($row) => ['categorie' => $row['id'] ?? 'aucune', 'type' => 'expense', 'periode' => 'perso', 'du' => $from->toDateString(), 'au' => $to->toDateString()];
    $yearly = (int) $savings->where('key', 'cut')->sum('saving') * 12;
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Où va l'argent</h1>
            <p>Quoi faire de votre dernière rentrée, et tout ce que vous dépensez par catégorie.</p>
        </div>
    </div>
    @include('_nav')

    @if ($plan)
        <section class="card income-plan" aria-labelledby="income-title">
            <span class="small muted">{{ $plan['label'] }} · {{ $plan['account'] }} · {{ Carbon::parse($plan['on'])->format('d/m') }}</span>
            <h2 id="income-title"><span class="m-pos m-amt">+{{ Money::format($plan['amount']) }}</span></h2>
            <p class="income-advice">{!! IncomeAdvisor::sentence($plan, $m) !!}</p>
            <div class="split-bar" aria-hidden="true">
                @foreach ($plan['parts'] as $part)
                    <span style="flex-grow:{{ $part['amount'] }};background:{{ IncomeAdvisor::COLORS[$part['key']] }}"></span>
                @endforeach
            </div>
            <ul class="split-list">
                @foreach ($plan['parts'] as $part)
                    <li>
                        <span class="swatch-dot" style="background:{{ IncomeAdvisor::COLORS[$part['key']] }}"></span>
                        <strong>{{ $part['label'] }}</strong>
                        <strong class="m-amt">{{ Money::format($part['amount']) }}</strong>
                        <p class="small muted">{!! $part['text'] !!}</p>
                    </li>
                @endforeach
            </ul>
            <p class="small" style="margin:.75rem 0 0"><a href="{{ route('advisor') }}">Voir mon bilan complet chez le conseiller</a></p>
        </section>
    @else
        <div class="alert alert-info">À votre prochaine rentrée d'argent, je vous dirai ici (et par notification) combien garder, combien vous verser et combien mettre de côté.</div>
    @endif

    <h2 id="depenses">Ce que vous dépensez</h2>
    <div class="filter-bar">
        @include('_scope')
        @include('_period', ['periods' => SpendingController::PERIODS, 'dates' => false, 'anchor' => '#depenses'])
    </div>

    @if ($spent['total'] === 0)
        <div class="card empty">
            <x-icon name="chart" />
            <h2>Aucune dépense sur cette période</h2>
            <p>Reliez votre banque ou mettez un relevé PDF : les dépenses se rangent toutes seules par catégorie.</p>
            <p><a class="btn" href="{{ route('import.create') }}"><x-icon name="upload" /> Mettre un relevé PDF</a></p>
        </div>
    @else
        <div class="card">
            <div class="donut-wrap">
                @include('_donut', ['items' => $spent['items'], 'total' => $spent['total']])
                <div>
                    <p style="margin:0 0 .75rem"><strong><x-money-amount :value="$spent['total']" /></strong> dépensés du {{ $from->format('d/m') }} au {{ $to->format('d/m') }}@if ($spent['change'] !== null), <span class="{{ $spent['change'] > 0 ? 'm-neg' : 'm-pos' }}">{{ abs($spent['change']) }}&nbsp;% de {{ $spent['change'] > 0 ? 'plus' : 'moins' }}</span> que d'habitude (<span class="m-amt">{{ Money::rounded($spent['usual']) }}</span>)@endif.</p>
                    <ul class="cat-list">
                        @foreach ($spent['groups'] as $group)
                            <li>
                                <span></span>
                                <span><strong>{{ $group['label'] }}</strong> <span class="small muted">{{ $group['share'] }}&nbsp;%</span></span>
                                <strong><x-money-amount :value="$group['amount']" /></strong>
                                <span class="cat-bar" aria-hidden="true"><span style="width:{{ max(2, $group['share']) }}%;background:var(--accent-strong)"></span></span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        </div>

        @if ($savings->isNotEmpty())
            <section class="section">
                <div class="section-head"><h2>Où faire des économies</h2></div>
                <div class="card">
                    <ul class="split-list">
                        @foreach ($savings as $tip)
                            <li>
                                <x-icon name="{{ $tip['key'] === 'rising' ? 'trend' : 'bulb' }}" />
                                <strong>{{ $tip['title'] }}</strong>
                                <strong class="m-amt">{{ $tip['key'] === 'rising' ? '+' : '−' }}{{ Money::rounded($tip['saving']) }}</strong>
                                @if ($tip['key'] === 'rising')
                                    <p class="small muted">{!! $m($tip['monthly']) !!} contre {!! $m($tip['usual']) !!} d'habitude à la même date. Levez le pied jusqu'à la fin du mois.</p>
                                @else
                                    <p class="small muted">{!! $m($tip['monthly']) !!} par mois en moyenne. Avec {{ MoneySpendingService::CUT }}&nbsp;% de moins, vous gardez {!! $m($tip['saving'] * 12) !!} par an.@unless ($tip['budget']) <a href="{{ route('categories.index') }}">Fixer un budget</a>@endunless</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($savings->where('key', 'cut')->count() > 1)
                        <p class="small" style="margin:.75rem 0 0">En tout : <strong>{!! $m($yearly) !!} par an</strong> de plus pour votre épargne ou vos projets.</p>
                    @endif
                </div>
            </section>
        @endif

        @foreach ($spent['groups'] as $group)
            <section class="section">
                <div class="section-head"><h2>{{ $group['label'] }}</h2><strong><x-money-amount :value="$group['amount']" /></strong></div>
                <div class="card">
                    <p class="small muted" style="margin-top:0">{{ Str::ucfirst($group['hint']) }}</p>
                    <ul class="cat-list">
                        @foreach ($group['rows'] as $row)
                            <li>
                                <span class="swatch-dot" style="background:{{ $row['color'] }}"></span>
                                <a href="{{ route('transactions.index', $range($row)) }}">{{ $row['name'] }} <span class="small muted">{{ $row['share'] }}&nbsp;%</span></a>
                                <strong><x-money-amount :value="$row['amount']" /></strong>
                                <span class="cat-bar" aria-hidden="true"><span style="width:{{ max(2, (int) round($row['amount'] * 100 / $group['amount'])) }}%;background:{{ $row['color'] }}"></span></span>
                                @if ($row['notable'])
                                    <span class="cat-note small {{ $row['change'] > 0 ? 'm-neg' : 'm-pos' }}">{{ abs($row['change']) }}&nbsp;% de {{ $row['change'] > 0 ? 'plus' : 'moins' }} que d'habitude (<span class="m-amt">{{ Money::rounded($row['usual']) }}</span>)</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @endforeach

        @if ($spent['transfers'])
            <p class="small muted">{{ $spent['transfers'] }} virement{{ $spent['transfers'] > 1 ? 's' : '' }} entre vos comptes, pas compté{{ $spent['transfers'] > 1 ? 's' : '' }} comme dépense : <a href="{{ route('advisor') }}#question">à confirmer chez le conseiller</a>.</p>
        @endif
    @endif

    @if ($history->isNotEmpty())
        <section class="section">
            <div class="section-head"><h2>Rentrées d'avant</h2></div>
            <div class="card">
                <ul class="split-list">
                    @foreach ($history as $old)
                        <li>
                            <span class="swatch-dot" style="background:var(--success)"></span>
                            <strong>{{ $old['label'] }} <span class="small muted">{{ Carbon::parse($old['on'])->format('d/m') }}</span></strong>
                            <strong class="m-pos m-amt">+{{ Money::rounded($old['amount']) }}</strong>
                            <p class="small muted">{!! IncomeAdvisor::sentence($old, $m) !!}</p>
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif

    <p class="small muted">Un conseil arrive par notification à chaque rentrée d'argent. <a href="{{ route('settings') }}">Régler les notifications</a></p>
@endsection
