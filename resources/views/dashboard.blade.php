@extends('layouts.app', ['title' => 'Résumé'])

@php
    use App\Services\MoneyStatsService;
    use App\Support\Money;
    $periodLabel = match ($period) {
        'semaine' => 'cette semaine',
        'annee' => 'cette année',
        'perso' => 'du '.$from->format('d/m/Y').' au '.$to->format('d/m/Y'),
        default => 'ce mois-ci',
    };
    $delta = function (int $now, int $before, bool $higherIsGood) {
        $change = MoneyStatsService::change($now, $before);
        if ($change === null) {
            return null;
        }
        $good = $higherIsGood ? $change >= 0 : $change <= 0;

        return ['text' => ($change > 0 ? '▲ +' : ($change < 0 ? '▼ ' : '= ')).$change.' %', 'class' => $change === 0 ? '' : ($good ? 'is-good' : 'is-bad')];
    };
    $scopeName = ['all' => 'perso + pro', 'perso' => 'perso', 'pro' => 'pro'][$scope];
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Résumé</h1>
            <p>{{ today()->locale('fr')->isoFormat('dddd D MMMM') }}</p>
        </div>
    </div>
    @include('_nav')
    <div class="filter-bar">
        @include('_scope')
        @include('_period', ['periods' => \App\Http\Controllers\DashboardController::PERIODS])
    </div>

    @if ($totals['income'] === 0 && $totals['expense'] === 0 && $latest->isEmpty())
        <div class="card getting-started">
            <h2>Bienvenue dans votre app Argent</h2>
            <p class="muted">Ajoutez une dépense avec le bouton « + » en haut à droite, importez un relevé de votre banque, ou réglez le solde de vos comptes.</p>
            <div class="money-actions">
                <button class="btn" type="button" data-open-sheet="money-add"><x-icon name="plus" /> Ajouter</button>
                <a class="btn btn-secondary" href="{{ route('import.create') }}"><x-icon name="upload" /> Mettre un relevé PDF</a>
                <a class="btn btn-secondary" href="{{ route('accounts.index') }}"><x-icon name="wallet" /> Mes comptes</a>
            </div>
        </div>
    @endif

    <div class="grid money-kpis">
        <a class="card kpi kpi-link" href="{{ route('accounts.index') }}">
            <span class="label">Solde {{ $scopeName }}</span>
            <span class="value"><x-money-amount :value="$balance" /></span>
            <span class="delta">Fin du mois estimée : <x-money-amount :value="$forecast" /></span>
        </a>
        <a class="card kpi kpi-link" href="{{ route('transactions.index', ['type' => 'income', 'periode' => $period, 'du' => $period === 'perso' ? $from->toDateString() : null, 'au' => $period === 'perso' ? $to->toDateString() : null]) }}">
            <span class="label">Gagné {{ $periodLabel }}</span>
            <span class="value m-pos"><x-money-amount :value="$totals['income']" /></span>
            @if ($d = $delta($totals['income'], $previous['income'], true))<span class="delta {{ $d['class'] }}">{{ $d['text'] }} vs avant</span>@endif
            @if ($lastYear && ($d = $delta($totals['income'], $lastYear['income'], true)))<span class="delta {{ $d['class'] }}">{{ $d['text'] }} vs {{ $lastYearLabel }}</span>@endif
        </a>
        <a class="card kpi kpi-link" href="{{ route('transactions.index', ['type' => 'expense', 'periode' => $period, 'du' => $period === 'perso' ? $from->toDateString() : null, 'au' => $period === 'perso' ? $to->toDateString() : null]) }}">
            <span class="label">Dépensé {{ $periodLabel }}</span>
            <span class="value m-neg"><x-money-amount :value="$totals['expense']" /></span>
            @if ($d = $delta($totals['expense'], $previous['expense'], false))<span class="delta {{ $d['class'] }}">{{ $d['text'] }} vs avant</span>@endif
            @if ($lastYear && ($d = $delta($totals['expense'], $lastYear['expense'], false)))<span class="delta {{ $d['class'] }}">{{ $d['text'] }} vs {{ $lastYearLabel }}</span>@endif
        </a>
        <div class="card kpi">
            <span class="label">{{ $totals['net'] >= 0 ? 'Gagné' : 'Perdu' }} au final</span>
            <span class="value"><x-money-amount :value="$totals['net']" signed /></span>
            @if ($totals['income'] > 0)
                <span class="delta">{{ $totals['net'] >= 0 ? 'Vous gardez '.(int) round($totals['net'] * 100 / $totals['income']).' %' : 'Vous dépensez '.(int) round($totals['expense'] * 100 / $totals['income']).' %' }} de ce qui est entré</span>
            @endif
        </div>
    </div>

    @if ($alerts)
        <div class="money-alerts" role="status" aria-label="Alertes">
            @foreach ($alerts as $alert)
                <a class="alert alert-{{ $alert['level'] === 'danger' ? 'error' : 'warning' }} money-alert" href="{{ $alert['url'] }}">
                    <strong>{{ $alert['title'] }}</strong> {{ $alert['text'] }} <span class="m-amt">{{ $alert['details'] }}</span>
                </a>
            @endforeach
        </div>
    @endif

    @if ($toClassify)
        <a class="alert alert-info money-alert" href="{{ route('transactions.classify') }}">
            <strong>{{ $toClassify }} opération{{ $toClassify > 1 ? 's' : '' }} à classer</strong> en perso ou pro (compte mixte).
        </a>
    @endif

    @if ($subscriptions)
        <a class="alert alert-info money-alert" href="{{ route('recurrings.index') }}#abonnements">
            <strong>{{ $subscriptions }} abonnement{{ $subscriptions > 1 ? 's' : '' }} repéré{{ $subscriptions > 1 ? 's' : '' }}</strong> dans vos relevés : {{ $subscriptions > 1 ? 'les ' : 'l\'' }}ajouter aux Fixes ?
        </a>
    @endif

    @if ($advisor['enough'] && $advisor['score'] !== null)
        @php [$gradeLabel, $gradeClass] = $advisor['grade']; $next = $advisor['plan']->first(); @endphp
        <a class="card advisor-card" href="{{ route('advisor') }}">
            <span class="score-ring score-{{ $gradeClass }}" style="--p: {{ $advisor['score'] }}" aria-hidden="true"><span><strong>{{ $advisor['score'] }}</strong><small>/100</small></span></span>
            <span>
                <strong>Votre conseiller · {{ $gradeLabel }}</strong>
                <p class="small muted">{!! ! $advisor['profile']['answered'] ? 'J\'ai quelques questions pour des conseils sur mesure.' : ($next ? 'À faire : '.$next['title'] : 'Rien d\'urgent. Voir le bilan complet.') !!}</p>
            </span>
        </a>
    @endif

    @if ($income || $live->isNotEmpty() || $latest->isNotEmpty())
        <div class="shortcuts">
        @if ($income)
            <a class="statement-shortcut" href="{{ route('spending') }}"><x-icon name="arrow-down" /> <span><strong><span class="m-amt">+{{ Money::rounded($income['amount']) }}</span> reçus : quoi en faire ?</strong><small>{!! \App\Services\IncomeAdvisor::sentence($income, fn (int $cents) => '<span class="m-amt">'.e(Money::rounded($cents)).'</span>') !!}</small></span></a>
        @endif
        @if ($live->isNotEmpty())
            <div class="statement-shortcut live-bar {{ $bankError ? 'has-error' : '' }}">
                <x-icon name="bank" />
                <a href="{{ route('banks.index') }}"><strong>{{ $bankError ? 'Banque à vérifier' : 'Comptes en direct' }}</strong><small>{{ $bankError ?? ($live->max('last_synced_at') ? 'Mis à jour '.\App\Http\Controllers\BankController::when($live->max('last_synced_at')) : 'Première mise à jour en attente') }}</small></a>
                <form method="POST" action="{{ route('banks.refresh') }}" data-busy="Mise à jour des comptes…">@csrf<button class="btn btn-sm btn-secondary" type="submit"><x-icon name="repeat" /> Actualiser</button></form>
            </div>
        @elseif ($latest->isNotEmpty())
            <a class="statement-shortcut" href="{{ route('banks.index') }}"><x-icon name="bank" /> <span><strong>Relier Qonto ou myPOS</strong><small>Les opérations arrivent toutes seules, jusqu'à aujourd'hui</small></span></a>
            <a class="statement-shortcut" href="{{ route('import.create') }}"><x-icon name="upload" /> <span><strong>Mettre un relevé PDF</strong><small>{{ $lastStatement ? 'Dernier relevé mis le '.$lastStatement->format('d/m/Y') : 'Toutes les opérations du mois d\'un coup' }}</small></span></a>
        @endif
        </div>
    @endif

    <section class="section">
        <div class="section-head"><h2>Entrées et sorties sur 12 mois</h2><a class="small" href="{{ route('reports.index') }}">Bilans</a></div>
        <div class="card">
            @include('_bars', ['series' => $monthly])
        </div>
    </section>

    <div class="grid grid-2">
        <section class="section">
            <div class="section-head"><h2>Où part l'argent</h2><span class="small muted">{{ $periodLabel }}</span></div>
            <div class="card">
                @if ($categories->isEmpty())
                    <p class="muted" style="margin:0">Aucune dépense sur cette période.</p>
                @else
                    <div class="donut-wrap">
                        @include('_donut', ['items' => $categories, 'total' => $totals['expense']])
                        <ul class="cat-list">
                            @foreach ($categories->take(7) as $item)
                                <li>
                                    <span class="swatch-dot" style="background:{{ $item['color'] }}"></span>
                                    <a href="{{ route('transactions.index', ['categorie' => $item['id'] ?? 'aucune', 'periode' => $period, 'du' => $period === 'perso' ? $from->toDateString() : null, 'au' => $period === 'perso' ? $to->toDateString() : null]) }}">{{ $item['name'] }}</a>
                                    <strong><x-money-amount :value="$item['amount']" /></strong>
                                    <span class="cat-bar" aria-hidden="true"><span style="width:{{ max(2, (int) round($item['amount'] * 100 / max(1, $categories->first()['amount']))) }}%;background:{{ $item['color'] }}"></span></span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </section>

        <section class="section">
            <div class="section-head"><h2>Objectifs</h2><a class="small" href="{{ route('goals.index') }}">{{ $goals->isEmpty() ? 'Ajouter' : 'Tout voir' }}</a></div>
            <div class="card">
                @forelse ($goals->take(4) as $item)
                    <div style="margin-bottom:.75rem">
                        <div class="goal-head"><strong>{{ $item['goal']->name }}</strong><span class="small">{{ $item['percent'] }} %</span></div>
                        <div class="progress is-{{ $item['status'] }}"><span style="width:{{ min(100, $item['percent']) }}%"></span></div>
                        <div class="goal-meta"><span><x-money-amount :value="$item['current']" /> / <x-money-amount :value="$item['target']" /></span><span>{{ $item['hint'] }}</span></div>
                    </div>
                @empty
                    <p class="muted" style="margin:0 0 .75rem">Fixez-vous un objectif : mettre de côté pour un projet, encaisser un montant par mois, ne pas dépasser un budget…</p>
                    <a class="btn btn-secondary btn-sm" href="{{ route('goals.index') }}"><x-icon name="target" /> Créer un objectif</a>
                @endforelse
            </div>
        </section>
    </div>

    @if ($budgets->isNotEmpty())
        <section class="section">
            <div class="section-head"><h2>Budgets de {{ today()->locale('fr')->isoFormat('MMMM') }}</h2><a class="small" href="{{ route('categories.index') }}">Modifier</a></div>
            <div class="card">
                @foreach ($budgets as $row)
                    @php $tone = $row['percent'] > 100 ? 'danger' : ($row['percent'] >= 85 ? 'warning' : 'success'); @endphp
                    <div style="margin-bottom:.6rem">
                        <div class="goal-head"><span><span class="swatch-dot" style="background:{{ $row['category']->color }}"></span>{{ $row['category']->name }}</span><span class="small"><x-money-amount :value="$row['spent']" /> / <x-money-amount :value="$row['budget']" /></span></div>
                        <div class="progress is-{{ $tone }}"><span style="width:{{ min(100, $row['percent']) }}%"></span></div>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @if ($trends->isNotEmpty() || $people->isNotEmpty())
        <div class="grid grid-2">
            @if ($trends->isNotEmpty())
                <section class="section">
                    <div class="section-head"><h2>Tendances du mois</h2><a class="small" href="{{ route('trends') }}">Détails</a></div>
                    <div class="card">
                        <ul class="trend-list">
                            @foreach ($trends as $row)
                                <li class="{{ $row['up'] ? 'is-up' : 'is-down' }}">
                                    <span class="trend-arrow" aria-hidden="true">{{ $row['up'] ? '▲' : '▼' }}</span>
                                    <span>{{ $row['sentence'] }} <span class="small muted m-amt">{{ Money::format($row['current']) }} contre {{ Money::format($row['usual']) }} à cette date.</span></span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </section>
            @endif
            @if ($people->isNotEmpty())
                <section class="section">
                    <div class="section-head"><h2>Qui me doit quoi</h2><a class="small" href="{{ route('loans.index') }}">Tout voir</a></div>
                    <div class="card">
                        <ul class="stat-list">
                            @foreach ($people->take(4) as $person)
                                @php $owed = $person->balance(); @endphp
                                <li><a href="{{ route('loans.show', $person) }}">{{ $person->name }} <span class="small muted">· {{ $owed > 0 ? 'vous doit' : 'vous lui devez' }}</span>@if ($person->isOverdue()) <span class="badge badge-danger">en retard</span>@endif</a>
                                    <strong class="{{ $owed > 0 ? 'm-pos' : 'm-neg' }}"><x-money-amount :value="abs($owed)" /></strong></li>
                            @endforeach
                        </ul>
                        <p class="money-note">On vous doit <strong><x-money-amount :value="$owedToMe" /></strong>@if ($iOwe) · vous devez <strong><x-money-amount :value="$iOwe" /></strong>@endif</p>
                    </div>
                </section>
            @endif
        </div>
    @endif

    <div class="grid grid-2">
        @if ($scope !== 'perso' && ! $quotes)
            <section class="section">
                <div class="section-head"><h2>App de devis</h2></div>
                <div class="card">
                    <p class="muted" style="margin-top:0">Reliez l'app à votre app de devis : les paiements reçus et les frais des chantiers arriveront tout seuls chaque semaine.</p>
                    <a class="btn btn-secondary btn-sm" href="{{ route('settings') }}#devis"><x-icon name="repeat" /> Relier l'app de devis</a>
                </div>
            </section>
        @elseif ($quotes)
            <section class="section">
                <div class="section-head"><h2>App de devis</h2><span class="small muted">{{ $periodLabel }}</span></div>
                <div class="card">
                    <ul class="stat-list">
                        <li><span>Encaissé (paiements reçus)</span><strong><x-money-amount :value="$quotes['collected']" /></strong></li>
                        <li><span>Frais des chantiers</span><strong><x-money-amount :value="-$quotes['spent']" /></strong></li>
                        <li><span>Gain des chantiers</span><strong><x-money-amount :value="$quotes['gain']" signed /></strong></li>
                        <li><a href="{{ $devisUrl }}/factures?status=unpaid" rel="noopener">Reste à encaisser</a><strong><x-money-amount :value="$quotes['to_collect']" /></strong></li>
                        <li><a href="{{ $devisUrl }}/devis" rel="noopener">Devis en attente ({{ $quotes['pending_quotes'] }})</a><strong><x-money-amount :value="$quotes['pending_amount']" /></strong></li>
                    </ul>
                    <div class="money-row" style="margin-top:.75rem">
                        <span class="small muted">
                            @if ($syncAccount)
                                Copié chaque lundi sur « {{ $syncAccount->name }} »{{ $lastSync ? ' · dernière mise à jour '.$lastSync->locale('fr')->diffForHumans() : '' }}
                            @else
                                Choisissez le compte pro dans les réglages.
                            @endif
                        </span>
                        <form method="POST" action="{{ route('sync') }}" data-busy="Mise à jour…">
                            @csrf
                            <button class="btn btn-sm btn-secondary" type="submit"><x-icon name="repeat" /> Mettre à jour</button>
                        </form>
                    </div>
                </div>
            </section>
        @endif

        <section class="section">
            <div class="section-head"><h2>D'ici la fin du mois</h2><a class="small" href="{{ route('calendar') }}">Calendrier</a></div>
            <div class="card">
                @if ($upcoming->isEmpty())
                    <p class="muted" style="margin:0">Rien de prévu. Ajoutez vos dépenses fixes (loyer, abonnements, crédit…) pour voir venir.</p>
                @else
                    <ul class="stat-list">
                        @foreach ($upcoming as $item)
                            <li><span>{{ $item['date']->format('d/m') }} · {{ $item['recurring']->label }}{{ $item['recurring']->isTransfer() ? ' → '.$item['recurring']->toAccount?->name : '' }}</span><strong>@if ($item['recurring']->isTransfer())<x-money-amount :value="$item['recurring']->amount" />@else<x-money-amount :value="$item['recurring']->amount" signed />@endif</strong></li>
                        @endforeach
                    </ul>
                @endif
                <p class="money-note">Solde estimé fin {{ today()->locale('fr')->isoFormat('MMMM') }} : <strong><x-money-amount :value="$forecast" /></strong></p>
            </div>
        </section>
    </div>

    <div class="grid grid-2">
        <section class="section">
            <div class="section-head"><h2>Comptes</h2><a class="small" href="{{ route('accounts.index') }}">Gérer</a></div>
            <div class="card">
                <ul class="stat-list">
                    @foreach ($accounts as $account)
                        <li><a href="{{ route('accounts.show', $account) }}"><span class="swatch-dot" style="background:{{ $account->color ?? '#8A99A6' }}"></span>{{ $account->name }} <span class="badge">{{ $account->scopeLabel() }}</span></a><strong><x-money-amount :value="$account->current_balance" /></strong></li>
                    @endforeach
                </ul>
            </div>
        </section>

        <section class="section">
            <div class="section-head"><h2>Derniers mouvements</h2><a class="small" href="{{ route('transactions.index') }}">Tout voir</a></div>
            <div class="card">
                @if ($latest->isEmpty())
                    <p class="muted" style="margin:0">Aucun mouvement pour l'instant.</p>
                @else
                    <ul class="stat-list">
                        @foreach ($latest as $t)
                            <li>
                                <a href="{{ route('transactions.edit', $t) }}" style="min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
                                    <span class="swatch-dot" style="background:{{ $t->category?->color ?? ($t->isTransfer() ? 'var(--accent-strong)' : '#B0BEC5') }}"></span>{{ $t->label }}
                                    <span class="small muted">· {{ $t->occurred_on->format('d/m') }}</span>
                                </a>
                                <strong><x-money-amount :value="$t->amount" signed /></strong>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>
    </div>

@endsection
