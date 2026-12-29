@extends('layouts.app', ['title' => 'Faisons connaissance'])

@php
    use App\Services\AdvisorProfile;
    use App\Support\Money;
    $old = fn (string $key, $default = null) => old('profile.'.$key, $answers[$key] ?? $default);
    $lowMonths = array_map('intval', (array) $old('low_months', []));
@endphp

@section('content')
    @include('_nav')

    <div class="page-head">
        <div>
            <h1>Faisons connaissance</h1>
            <p>Comme lors d'un premier rendez-vous chez un conseiller : quelques questions sur votre situation, pour des conseils faits pour vous. 2 minutes, modifiable à tout moment. Vos réponses restent dans l'app.</p>
        </div>
    </div>

    <form method="POST" action="{{ route('advisor.profile.store') }}" class="advisor-questions">
        @csrf
        @foreach (AdvisorProfile::QUESTIONS as $key => [$question, $help, $options, $multiple])
            @php $value = $old($key, $multiple ? [] : null); @endphp
            <fieldset class="card q-block">
                <legend>{{ $question }}</legend>
                @if ($help)<p class="small muted">{{ $help }}</p>@endif
                <div class="q-options">
                    @foreach ($options as $option => $label)
                        <label class="q-choice">
                            @if ($multiple)
                                <input type="checkbox" name="profile[{{ $key }}][]" value="{{ $option }}" @checked(in_array($option, (array) $value, true))>
                            @else
                                <input type="radio" name="profile[{{ $key }}]" value="{{ $option }}" @checked((string) $value === (string) $option)>
                            @endif
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
                @error('profile.'.$key)<span class="error">{{ $message }}</span>@enderror

                @if ($key === 'income')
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

            @if ($key === 'housing')
                <fieldset class="card q-block">
                    <legend>Épargne que vous avez ailleurs</legend>
                    <p class="small muted">Livrets ou comptes que vous ne suivez pas dans l'app : le conseiller en tient compte pour votre épargne de précaution.</p>
                    <div class="field @error('profile.outside') has-error @enderror">
                        <label for="outside">Montant approximatif (€)</label>
                        <input id="outside" class="amount-input" type="text" name="profile[outside]" inputmode="decimal" placeholder="0" autocomplete="off"
                            value="{{ old('profile.outside', ($answers['outside'] ?? 0) > 0 ? Money::format((int) $answers['outside'], false) : '') }}">
                        @error('profile.outside')<span class="error">{{ $message }}</span>@enderror
                    </div>
                </fieldset>
            @endif
        @endforeach

        <div class="form-actions">
            <button class="btn" type="submit"><x-icon name="check" /> Enregistrer mes réponses</button>
            <a class="btn btn-secondary" href="{{ route('advisor') }}">Plus tard</a>
        </div>
        <p class="money-note">Vous pouvez laisser une question sans réponse. Rien ne sort de l'app : le conseiller calcule tout ici, avec vos chiffres.</p>
    </form>
@endsection
