{{-- Un conseil : ce que ça dit, quoi faire, pourquoi, et son suivi (fait, plus tard). --}}
@php [$levelLabel, $levelClass] = ['danger' => ['Urgent', 'badge-danger'], 'warning' => ['À faire', 'badge-warning'], 'info' => ['Conseil', 'badge-info']][$item['level']]; @endphp
<div class="advisor-item-head">
    <span class="badge {{ $levelClass }}">{{ $levelLabel }}</span>
    @if (in_array($item['key'], (array) session('advisor_new', []), true))<span class="badge badge-success">Nouveau</span>@endif
    @if ($item['priority'])<span class="badge badge-info">Votre priorité</span>@endif
    <h3>{!! $item['title'] !!}</h3>
</div>
<p>{!! $item['text'] !!}</p>
@if ($item['action'])<p class="advisor-action"><x-icon name="chevron-right" /> <span>{!! $item['action'] !!}</span></p>@endif
@if ($item['followed'] && $item['followed']['state'] === 'done')
    <p class="small muted">Vous l'aviez noté comme fait le {{ $item['followed']['at']->format('d/m') }} : ça ne se voit pas encore dans vos chiffres.</p>
@endif
<details>
    <summary class="small">Pourquoi c'est important</summary>
    <p class="small muted">{!! $item['why'] !!}</p>
</details>
<form method="POST" action="{{ route('advisor.follow') }}" class="advisor-follow">
    @csrf
    <input type="hidden" name="advice" value="{{ $item['key'] }}">
    @if ($item['url'])<a class="btn btn-sm btn-secondary" href="{{ $item['url'] }}">{{ $item['link'] }}</a>@endif
    <button class="btn btn-sm btn-secondary" type="submit" name="state" value="done"><x-icon name="check" /> C'est fait</button>
    <button class="btn btn-sm btn-secondary" type="submit" name="state" value="later">Plus tard</button>
</form>
