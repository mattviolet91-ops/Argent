@extends('layouts.app', ['title' => 'Faisons connaissance', 'back' => route('advisor')])

@php
    use App\Services\AdvisorProfile;
    use App\Support\Money;
    $old = fn (string $key, $default = null) => old('profile.'.$key, $answers[$key] ?? $default);
    $lowMonths = array_map('intval', (array) $old('low_months', []));
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Faisons connaissance</h1>
            <p>Comme lors d'un premier rendez-vous chez un conseiller : votre situation, vos chantiers, vos projets. Répondez à ce que vous voulez, c'est modifiable à tout moment. Vos réponses restent dans l'app.</p>
        </div>
    </div>

    <form method="POST" action="{{ route('advisor.profile.store') }}" class="advisor-questions stack">
        @csrf
        @foreach (AdvisorProfile::SECTIONS as $section => $keys)
            <h2 class="section-title">{{ $section }}</h2>
            @foreach ($keys as $key)
                @continue(! $profile->applies($key, false))
                @if (isset(AdvisorProfile::AMOUNTS[$key]))
                    @php [$question, $help, $none] = AdvisorProfile::AMOUNTS[$key]; $known = $answers[$key] ?? null; @endphp
                    <fieldset class="card q-block">
                        <legend>{{ $question }}</legend>
                        <p class="small muted">{{ $help }}{{ $none ? ' « 0 » s\'il n\'y en a pas.' : '' }}</p>
                        <div class="field @error('profile.'.$key) has-error @enderror">
                            <label for="q-{{ $key }}">Montant approximatif (€)</label>
                            <input id="q-{{ $key }}" class="amount-input" type="text" name="profile[{{ $key }}]" inputmode="decimal" autocomplete="off"
                                value="{{ old('profile.'.$key, $known !== null ? Money::format((int) $known, false) : '') }}">
                            @error('profile.'.$key)<span class="error">{{ $message }}</span>@enderror
                        </div>
                    </fieldset>
                    @continue
                @endif
                @php [$question, $help, $options, $multiple] = AdvisorProfile::QUESTIONS[$key]; $value = $old($key, $multiple ? [] : null); @endphp
                <fieldset class="card q-block">
                    <legend>{{ $question }}</legend>
                    @if ($help)<p class="small muted">{{ $help }}</p>@endif
                    <div class="q-options">
                        @foreach ($options as $option => $label)
                            <label class="q-choice">
                                @if ($multiple)
                                    <input type="checkbox" name="profile[{{ $key }}][]" value="{{ $option }}" @checked(in_array($option, (array) $value, true))>
                                @else
                                    <input type="radio" name="profile[{{ $key }}]" value="{{ $option }}" @checked($value !== null && (string) $value === (string) $option)>
                                @endif
                                <span>{{ $label }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('profile.'.$key)<span class="error">{{ $message }}</span>@enderror

                    @if ($key === 'income' && $profile->applies('low_months', false))
                        <div class="q-sub">
                            <p class="small"><strong>Vos mois creux</strong> <span class="muted">(peu de chantiers, chaque année)</span></p>
                            @if ($suggestedLowMonths)
                                <p class="small muted">D'après vos encaissements : {{ AdvisorProfile::monthList($suggestedLowMonths) }}.</p>
                            @endif
                            <div class="q-months">
                                @foreach (AdvisorProfile::MONTHS as $number => $name)
                                    <label class="q-month"><input type="checkbox" name="profile[low_months][]" value="{{ $number }}" @checked(in_array($number, $lowMonths, true))> <span>{{ ['', 'janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'][$number] }}</span></label>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </fieldset>
            @endforeach
        @endforeach

        <div class="form-actions">
            <button class="btn" type="submit"><x-icon name="check" /> Enregistrer mes réponses</button>
            <a class="btn btn-secondary" href="{{ route('advisor') }}">Plus tard</a>
        </div>
        <p class="money-note">Vous pouvez laisser une question sans réponse. Rien ne sort de l'app : le conseiller calcule tout ici, avec vos chiffres.</p>
    </form>
@endsection
