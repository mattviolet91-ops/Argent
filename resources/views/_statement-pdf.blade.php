{{-- Relevé d'un compte en PDF, d'un mois à un autre. $accounts : les comptes au choix, ou $account : celui de la page. --}}
@php $account ??= null; @endphp
<form method="GET" action="{{ route('accounts.statement') }}" class="section" target="_blank" data-share-file>
    <div class="section-head"><h2>Relevé {{ $account ? 'du compte' : 'd\'un compte' }} en PDF</h2></div>
    <div class="card">
        <p class="small muted" style="margin-top:0">Toutes les opérations avec le solde après chacune, le total des entrées et des sorties. À garder ou à envoyer au comptable.</p>
        <div class="form-grid cols-2">
            @if ($account)
                <input type="hidden" name="compte" value="{{ $account->id }}">
            @else
                <div class="field span-2">
                    <label for="releve-compte">Compte</label>
                    <select id="releve-compte" name="compte">@foreach ($accounts as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach</select>
                </div>
            @endif
            @foreach (['du' => 'De', 'au' => 'À'] as $name => $label)
                <div class="field">
                    <label for="releve-{{ $name }}">{{ $label }}</label>
                    <select id="releve-{{ $name }}" name="{{ $name }}">
                        @for ($i = 0; $i < 24; $i++)
                            @php $option = today()->startOfMonth()->subMonthsNoOverflow($i); @endphp
                            <option value="{{ $option->format('Y-m') }}" @selected($i === (today()->day <= 10 ? 1 : 0))>{{ ucfirst($option->locale('fr')->isoFormat('MMMM YYYY')) }}</option>
                        @endfor
                    </select>
                </div>
            @endforeach
        </div>
        <div class="form-actions"><button class="btn" type="submit"><x-icon name="file" /> Relevé PDF</button></div>
    </div>
</form>
