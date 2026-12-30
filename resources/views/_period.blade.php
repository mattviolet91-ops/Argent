{{-- Choix de la période, en menu. $periods : clé => libellé ; $dates : proposer aussi des dates libres ; $anchor : où revenir. --}}
@php $dates ??= true; @endphp
<form method="GET" action="{{ url()->current() }}{{ $anchor ?? '' }}" class="period" data-period>
    @foreach (request()->except(['periode', 'du', 'au', 'page']) as $key => $value)
        @if (is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
    @endforeach
    <label class="pull-down"><span class="visually-hidden">Période</span>
        <select name="periode" data-period-select autocomplete="off">
            @foreach ($periods as $key => $label)
                <option value="{{ $key }}" @selected($period === $key)>{{ $label }}</option>
            @endforeach
            @if ($dates)<option value="perso" @selected($period === 'perso')>Dates…</option>@endif
        </select>
    </label>
    @if ($dates)
        <div class="period-dates" data-period-dates @if ($period !== 'perso') hidden @endif>
            <input type="date" name="du" value="{{ $from->toDateString() }}" aria-label="Du" @disabled($period !== 'perso')>
            <input type="date" name="au" value="{{ $to->toDateString() }}" aria-label="Au" @disabled($period !== 'perso')>
            <button class="btn" type="submit">OK</button>
        </div>
    @endif
</form>
