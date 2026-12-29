@extends('layouts.app', ['title' => 'Conseiller'])

@php
    use App\Support\Money;
    $levels = [
        'danger' => ['Urgent', 'badge-danger'],
        'warning' => ['À faire', 'badge-warning'],
        'info' => ['Conseil', 'badge-info'],
    ];
    $f = $report['figures'];
    $period = $report['from']->locale('fr')->isoFormat('MMMM').' → '.$report['to']->locale('fr')->isoFormat('MMMM YYYY');
@endphp

@section('content')
    @include('_nav')

    <div class="page-head">
        <div>
            <h1>{{ auth()->user()?->name ? 'Bonjour '.\Illuminate\Support\Str::before(auth()->user()->name, ' ').',' : 'Votre conseiller' }}</h1>
            <p>Un bilan de votre situation et des conseils chiffrés, comme chez un conseiller financier, calculés avec vos chiffres ({{ $report['months'] > 1 ? 'moyenne de '.$period : 'derniers mouvements' }}). Mis à jour à chaque visite.</p>
        </div>
    </div>

    @if (! $report['profile']['answered'])
        <div class="card advisor-meet">
            <x-icon name="bulb" />
            <div>
                <h2>Faisons connaissance</h2>
                <p class="small">Comme un conseiller lors du premier rendez-vous, j'ai quelques questions : votre statut, vos rentrées qui montent et descendent, vos mois creux, votre famille, vos projets, votre protection en cas d'arrêt… Les conseils seront faits pour votre situation.</p>
                <a class="btn" href="{{ route('advisor.profile') }}">Répondre aux questions</a>
            </div>
        </div>
    @endif

    @if (! $report['enough'])
        <div class="card empty">
            <x-icon name="bulb" />
            <h2>Pas encore assez de chiffres</h2>
            <p>Le conseiller a besoin d'au moins un mois de mouvements pour faire votre bilan (3 mois, c'est idéal). Importez les relevés PDF de vos comptes perso et pro.</p>
            <p><a class="btn" href="{{ route('import.create') }}"><x-icon name="upload" /> Importer un relevé</a></p>
        </div>
    @else
        <div class="grid grid-2 advisor-top">
            <div class="card advisor-score">
                @php [$gradeLabel, $gradeClass] = $report['grade'] ?? ['—', 'info']; @endphp
                <div class="score-ring score-{{ $gradeClass }}" style="--p: {{ $report['score'] ?? 0 }}" role="img" aria-label="Note : {{ $report['score'] }} sur 100">
                    <span><strong>{{ $report['score'] ?? '—' }}</strong><small>/100</small></span>
                </div>
                <div>
                    <h2>{{ $gradeLabel }}</h2>
                    <p class="small muted">
                        @if ($report['plan']->isEmpty())
                            Rien d'urgent : continuez comme ça, et revenez après le prochain relevé.
                        @else
                            {{ $report['plan']->count() }} action{{ $report['plan']->count() > 1 ? 's' : '' }} prioritaire{{ $report['plan']->count() > 1 ? 's' : '' }} ci-dessous pour améliorer votre note.
                        @endif
                    </p>
                </div>
            </div>
            <div class="card">
                <h2>Les chiffres du bilan <span class="small muted">· par mois</span></h2>
                <ul class="stat-list">
                    <li><span>Ce qui arrive (perso)</span><strong><span class="m-amt">{{ Money::rounded($f['inflow']) }}</span></strong></li>
                    <li><span>Dépenses perso</span><strong><span class="m-amt">{{ Money::rounded($f['spend']) }}</span></strong></li>
                    <li><span>Mis de côté</span><strong class="{{ $f['saved'] >= 0 ? 'm-pos' : 'm-neg' }}"><span class="m-amt">{{ Money::rounded($f['saved'], true) }}</span></strong></li>
                    <li><span>Épargne disponible (livrets)</span><strong><span class="m-amt">{{ Money::rounded($f['liquid']) }}</span></strong></li>
                    @if ($f['credit_monthly'] > 0)
                        <li><span>Crédits perso</span><strong><span class="m-amt">{{ Money::rounded($f['credit_monthly']) }}</span></strong></li>
                    @endif
                    @if ($f['pro_income'] > 0 || $f['pro_expense'] > 0)
                        <li><span>Pro : encaissé / dépensé</span><strong><span class="m-amt">{{ Money::rounded($f['pro_income']) }}</span> / <span class="m-amt">{{ Money::rounded($f['pro_expense']) }}</span></strong></li>
                    @endif
                </ul>
            </div>
        </div>

        <div class="card">
            <h2>Votre bilan, point par point</h2>
            <ul class="advisor-pillars">
                @foreach ($report['pillars'] as $pillar)
                    @php $s = $pillar['score']; @endphp
                    <li>
                        <div class="advisor-pillar-head"><span>{{ $pillar['label'] }}</span><strong>{{ $s === null ? '—' : $s.'/100' }}</strong></div>
                        <div class="progress"><span style="width: {{ $s ?? 0 }}%; background: var(--{{ $s === null ? 'border' : ($s >= 80 ? 'success' : ($s >= 50 ? 'warning' : 'danger')) }})"></span></div>
                        <span class="small muted">{{ $pillar['summary'] }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($report['plan']->isNotEmpty())
        <h2 class="section-title">Votre plan d'action</h2>
        <ol class="advisor-plan">
            @foreach ($report['plan'] as $item)
                <li class="card">
                    <span class="badge {{ $levels[$item['level']][1] }}">{{ $levels[$item['level']][0] }}</span>
                    <h3>{!! $item['title'] !!}</h3>
                    @if ($item['action'])
                        <p class="advisor-action"><x-icon name="chevron-right" /> <span>{!! $item['action'] !!}</span></p>
                    @else
                        <p class="small">{!! $item['text'] !!}</p>
                    @endif
                    @if ($item['url'])<a class="small" href="{{ $item['url'] }}">{{ $item['link'] }}</a>@endif
                </li>
            @endforeach
        </ol>
    @endif

    @if ($report['advice']->isNotEmpty())
        <h2 class="section-title">Tous les conseils</h2>
        <ul class="list advisor-list">
            @foreach ($report['advice'] as $item)
                <li class="advisor-item advisor-{{ $item['level'] }}">
                    <div class="advisor-item-head">
                        <span class="badge {{ $levels[$item['level']][1] }}">{{ $levels[$item['level']][0] }}</span>
                        <h3>{!! $item['title'] !!}</h3>
                    </div>
                    <p>{!! $item['text'] !!}</p>
                    @if ($item['action'])<p class="advisor-action"><x-icon name="chevron-right" /> <span>{!! $item['action'] !!}</span></p>@endif
                    <details>
                        <summary class="small">Pourquoi c'est important</summary>
                        <p class="small muted">{!! $item['why'] !!}</p>
                    </details>
                    @if ($item['url'])<a class="btn btn-sm btn-secondary" href="{{ $item['url'] }}">{{ $item['link'] }}</a>@endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($report['strengths']->isNotEmpty())
        <h2 class="section-title">Vos points forts</h2>
        <ul class="list advisor-list">
            @foreach ($report['strengths'] as $item)
                <li class="advisor-item advisor-success">
                    <div class="advisor-item-head"><span class="badge badge-success"><x-icon name="check" /> Bien</span><h3>{!! $item['title'] !!}</h3></div>
                    <p>{!! $item['text'] !!}</p>
                    <p class="small muted">{!! $item['why'] !!}</p>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($report['profile']['answered'])
        <div class="card advisor-profile-card">
            <div class="card-head"><h2>Ce que je sais de vous</h2><a class="small" href="{{ route('advisor.profile') }}">Modifier</a></div>
            <div class="chips">
                @foreach ($report['profile']['summary'] as $line)<span class="chip">{{ $line }}</span>@endforeach
            </div>
        </div>
    @endif

    <p class="money-note">Ces conseils sont calculés par l'app avec vos chiffres, selon les règles qu'utilisent les conseillers (épargne de précaution, taux d'épargne, endettement…). Ils ne remplacent pas un conseiller agréé pour choisir un placement. Une question précise sur un achat ? <a href="{{ route('afford') }}">Puis-je me le permettre ?</a></p>
@endsection
