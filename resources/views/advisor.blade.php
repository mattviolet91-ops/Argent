@extends('layouts.app', ['title' => 'Conseiller'])

@php
    use App\Support\Money;
    use Illuminate\Support\Carbon;
    $f = $report['figures'];
    $period = $report['from']->locale('fr')->isoFormat('MMMM').' → '.$report['to']->locale('fr')->isoFormat('MMMM YYYY');
    $question = $questions->first();
    // Évolution : la note d'un mois précédent (le plus récent).
    $before = array_slice(array_diff_key($scores, [today()->format('Y-m') => 0]), -1, 1, true);
    $others = $report['advice']->slice($report['plan']->count());
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ auth()->user()?->name ? 'Bonjour '.\Illuminate\Support\Str::before(auth()->user()->name, ' ') : 'Votre conseiller' }}</h1>
            <p>Un bilan de votre situation et des conseils chiffrés, comme chez un conseiller financier, calculés avec vos chiffres ({{ $report['months'] > 1 ? 'moyenne de '.$period : 'derniers mouvements' }}). Mis à jour à chaque visite.</p>
        </div>
    </div>
    @include('_nav')

    @if ($question)
        <form method="POST" action="{{ route('advisor.answer') }}" class="card advisor-question" id="question">
            @csrf
            <input type="hidden" name="question" value="{{ $question['key'] }}">
            <div class="advisor-question-head">
                <span class="small muted advisor-question-count"><x-icon name="bulb" /> Une question pour vous</span>
                <span class="small muted">Profil : {{ $report['profile']['progress'] }} %</span>
            </div>
            <div class="progress" role="img" aria-label="Questions répondues : {{ $report['profile']['progress'] }} %"><span style="width: {{ $report['profile']['progress'] }}%"></span></div>
            <h2>{!! $question['title'] !!}</h2>
            @if ($question['help'])<p class="small muted">{!! $question['help'] !!}</p>@endif
            @if ($question['type'] === 'amount')
                <div class="field @error('montant') has-error @enderror">
                    <label for="montant">Montant approximatif (€)</label>
                    <input id="montant" class="amount-input" type="text" name="montant" inputmode="decimal" autocomplete="off" placeholder="0" value="{{ old('montant') }}">
                    @error('montant')<span class="error">{{ $message }}</span>@enderror
                </div>
            @elseif ($question['type'] === 'multi')
                <div class="advisor-answers {{ $question['compact'] ? 'is-compact' : '' }}">
                    @foreach ($question['options'] as $value => $label)
                        <label class="q-choice"><input type="checkbox" name="choices[]" value="{{ $value }}" @checked(in_array($value, $question['preset'], true))> <span>{{ $label }}</span></label>
                    @endforeach
                </div>
            @else
                <div class="advisor-answers {{ $question['compact'] ? 'is-compact' : '' }}">
                    @foreach ($question['options'] as $value => $label)
                        <button class="btn btn-secondary" type="submit" name="answer" value="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
            @if ($question['type'] !== 'choice')
                <div class="advisor-validate">
                    <button class="btn" type="submit" name="answer" value="ok"><x-icon name="check" /> Valider</button>
                    @if ($question['none'])<button class="btn btn-secondary" type="submit" name="answer" value="none">{{ $question['none'] }}</button>@endif
                </div>
            @endif
            <p class="small advisor-question-foot">
                <button class="link-btn small" type="submit" name="answer" value="skip">Passer</button>
                <a href="{{ route('advisor.profile') }}">
                    @if ($report['profile']['answered'])
                        Voir mes réponses
                    @else
                        Tout remplir d'un coup
                    @endif
                </a>
            </p>
        </form>
    @endif

    @if (! $report['enough'])
        <div class="card empty">
            <x-icon name="bulb" />
            <h2>Pas encore assez de chiffres</h2>
            <p>Le conseiller a besoin d'au moins un mois de mouvements pour faire votre bilan (3 mois, c'est idéal). Importez les relevés PDF de vos comptes perso et pro.</p>
            <p><a class="btn" href="{{ route('import.create') }}"><x-icon name="upload" /> Mettre mes relevés PDF</a></p>
        </div>
    @else
        <div class="card advisor-score">
            @php [$gradeLabel, $gradeClass] = $report['grade'] ?? ['—', 'info']; @endphp
            <div class="score-ring score-{{ $gradeClass }}" style="--p: {{ $report['score'] ?? 0 }}" role="img" aria-label="Note : {{ $report['score'] }} sur 100">
                <span><strong>{{ $report['score'] ?? '—' }}</strong><small>/100</small></span>
            </div>
            <div>
                <h2>{{ $gradeLabel }}</h2>
                @if ($before && $report['score'] !== null)
                    @php $gap = $report['score'] - current($before); $since = Carbon::parse(key($before).'-01')->locale('fr')->isoFormat('MMMM'); @endphp
                    <p class="small {{ $gap > 0 ? 'm-pos' : ($gap < 0 ? 'm-neg' : 'muted') }}">{{ $gap === 0 ? 'Stable' : ($gap > 0 ? '+' : '−').abs($gap).' point'.(abs($gap) > 1 ? 's' : '') }} depuis {{ $since }}</p>
                @endif
                <p class="small muted">
                    @if ($report['plan']->isEmpty())
                        Rien d'urgent : continuez comme ça, et revenez après le prochain relevé.
                    @else
                        {{ $report['plan']->count() }} action{{ $report['plan']->count() > 1 ? 's' : '' }} prioritaire{{ $report['plan']->count() > 1 ? 's' : '' }} ci-dessous.
                    @endif
                </p>
            </div>
        </div>

        @if ($pay = $report['pay'])
            <section class="section">
                <div class="section-head"><h2>Combien vous verser ce mois-ci</h2></div>
                <div class="card advisor-pay">
                    <p class="advisor-pay-amount"><span class="m-amt">{{ Money::rounded($pay['amount']) }}</span></p>
                    <p class="small">
                        @if ($pay['short'] > 0)
                            C'est moins que votre minimum pour vivre (<span class="m-amt">{{ Money::rounded($pay['minimum']) }}</span>) : il manque <span class="m-amt">{{ Money::rounded($pay['short']) }}</span>, à prendre sur l'épargne plutôt qu'en découvert.
                        @elseif ($pay['on_minimum'])
                            De quoi atteindre votre minimum pour vivre. J'entame un peu l'avance du compte pro, à refaire dès la prochaine rentrée. Votre fixe idéal : <span class="m-amt">{{ Money::rounded($pay['target']) }}</span>.
                        @elseif ($pay['paid'] >= $pay['target'])
                            C'est fait : vous vous êtes déjà versé <span class="m-amt">{{ Money::rounded($pay['paid']) }}</span> ce mois-ci. Laissez le reste sur le compte pro pour les mois creux.
                        @elseif ($pay['amount'] < $pay['target'] - $pay['paid'] - 1000)
                            Le compte pro ne permet pas plus sans entamer votre avance. Votre fixe idéal : <span class="m-amt">{{ Money::rounded($pay['target']) }}</span>.
                        @else
                            Votre fixe conseillé{{ $pay['paid'] > 0 ? ', moins ce que vous vous êtes déjà versé' : '' }}, même si le mois est bon : le surplus paiera les mois creux.{{ $pay['months'] >= 2 ? ' Sans nouvelle rentrée, le compte pro peut le payer '.$pay['months'].' mois.' : '' }}
                        @endif
                    </p>
                    <details class="small">
                        <summary>Le calcul</summary>
                        <ul class="stat-list">
                            <li><span>Sur les comptes pro</span><strong class="m-amt">{{ Money::rounded($pay['cash']) }}</strong></li>
                            <li><span>À garder : {{ $pay['keep_months'] }} mois de dépenses pro{{ $pay['keep_reason'] ? ' ('.$pay['keep_reason'].')' : '' }}</span><strong class="m-amt">{{ Money::rounded(-$pay['keep']) }}</strong></li>
                            <li><span>Disponible pour vous</span><strong class="m-amt">{{ Money::rounded($pay['available']) }}</strong></li>
                            <li><span>Fixe conseillé (dépenses perso + 10 %)</span><strong class="m-amt">{{ Money::rounded($pay['target']) }}</strong></li>
                            @if ($pay['minimum'] > 0)<li><span>Votre minimum pour vivre</span><strong class="m-amt">{{ Money::rounded($pay['minimum']) }}</strong></li>@endif
                            @if ($pay['paid'] > 0)<li><span>Déjà versé ce mois-ci</span><strong class="m-amt">{{ Money::rounded($pay['paid']) }}</strong></li>@endif
                        </ul>
                        <p class="muted">Vos cotisations ne sont pas déduites à part : gardez de quoi les payer si une échéance approche.</p>
                    </details>
                </div>
            </section>
        @endif
    @endif

    <div id="conseils" class="stack">
    @if ($report['plan']->isNotEmpty())
        <h2 class="section-title">Votre plan d'action</h2>
        <ol class="advisor-plan">
            @foreach ($report['plan'] as $item)
                <li class="card advisor-item">@include('_advisor-item')</li>
            @endforeach
        </ol>
    @endif

    @if ($others->isNotEmpty())
        <h2 class="section-title">Les autres conseils</h2>
        <ul class="list advisor-list">
            @foreach ($others->take(4) as $item)
                <li class="advisor-item advisor-{{ $item['level'] }}">@include('_advisor-item')</li>
            @endforeach
        </ul>
        @if ($others->count() > 4)
            @php $more = $others->slice(4); @endphp
            <details class="advisor-more" @if ($more->whereIn('key', (array) session('advisor_new', []))->isNotEmpty()) open @endif>
                <summary class="btn btn-secondary">Voir {{ $more->count() > 1 ? 'les '.$more->count().' conseils suivants' : 'le conseil suivant' }}</summary>
                <ul class="list advisor-list">
                    @foreach ($more as $item)
                        <li class="advisor-item advisor-{{ $item['level'] }}">@include('_advisor-item')</li>
                    @endforeach
                </ul>
            </details>
        @endif
    @endif

    @if ($report['aside']->isNotEmpty())
        <details class="card advisor-aside">
            <summary>{{ $report['aside']->count() }} conseil{{ $report['aside']->count() > 1 ? 's' : '' }} fait{{ $report['aside']->count() > 1 ? 's' : '' }} ou remis à plus tard</summary>
            <ul class="stat-list">
                @foreach ($report['aside'] as $item)
                    <li><span>{!! $item['title'] !!} <span class="small muted">· {{ $item['followed']['state'] === 'done' ? 'fait' : 'remis' }} le {{ $item['followed']['at']->format('d/m') }}</span></span>
                        <form method="POST" action="{{ route('advisor.follow') }}">@csrf<input type="hidden" name="advice" value="{{ $item['key'] }}"><button class="link-btn small" type="submit" name="state" value="show">Réafficher</button></form></li>
                @endforeach
            </ul>
        </details>
    @endif
    </div>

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

    @if ($report['enough'])
        <section class="section" id="chiffres">
            <div class="section-head"><h2>Les chiffres du bilan <span class="small muted">· par mois</span></h2></div>
            <div class="card">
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
                @if ($report['exceptional']->isNotEmpty())
                    <details class="small" style="margin-top:.5rem">
                        <summary>{{ $report['exceptional']->count() }} opération{{ $report['exceptional']->count() > 1 ? 's' : '' }} exceptionnelle{{ $report['exceptional']->count() > 1 ? 's' : '' }} mise{{ $report['exceptional']->count() > 1 ? 's' : '' }} à part</summary>
                        <ul class="stat-list">
                            @foreach ($report['exceptional'] as $t)
                                <li><span>{{ $t->label }} <span class="muted">· {{ $t->occurred_on->format('d/m') }} · <span class="m-amt">{{ Money::rounded($t->amount) }}</span></span></span>
                                    <form method="POST" action="{{ route('advisor.count') }}">@csrf<input type="hidden" name="operation" value="{{ $t->id }}"><button class="link-btn small" type="submit">Recompter</button></form></li>
                            @endforeach
                        </ul>
                    </details>
                @endif
            </div>
        </section>

        <section class="section">
            <div class="section-head"><h2>Votre bilan, point par point</h2></div>
            <div class="card">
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
        </section>
    @endif

    @if ($report['profile']['answered'])
        <section class="section">
            <div class="section-head"><h2>Ce que je sais de vous</h2><a class="small" href="{{ route('advisor.profile') }}">Modifier</a></div>
            <div class="card advisor-profile-card">
                <div class="chips">
                    @foreach ($report['profile']['summary'] as $line)<span class="chip">{!! $line !!}</span>@endforeach
                </div>
                @if ($report['profile']['progress'] < 100)<p class="small muted" style="margin:.75rem 0 0">Je connais {{ $report['profile']['progress'] }} % de votre situation. <a href="{{ route('advisor.profile') }}">Compléter</a></p>@endif
            </div>
        </section>
    @endif

    <p class="money-note">Ces conseils sont calculés par l'app avec vos chiffres, selon les règles qu'utilisent les conseillers (épargne de précaution, taux d'épargne, endettement…). Ils ne remplacent pas un conseiller agréé pour choisir un placement. Une question précise sur un achat ? <a href="{{ route('afford') }}">Puis-je me le permettre ?</a></p>
@endsection
