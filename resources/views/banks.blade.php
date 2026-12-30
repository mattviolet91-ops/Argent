@extends('layouts.app', ['title' => 'Banques en direct'])

@php $when = fn ($at) => \App\Http\Controllers\BankController::when($at); @endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Banques en direct</h1>
            <p>Vos opérations arrivent toutes seules, toutes les 15 minutes, jusqu'à aujourd'hui. L'app ne fait que lire : elle ne paie rien et ne vire rien.</p>
        </div>
    </div>
    @include('_nav')

    @if ($banks->contains('configured', true))
        <form method="POST" action="{{ route('banks.refresh') }}" class="action-bar" data-busy="Mise à jour des comptes…">
            @csrf
            <button class="btn" type="submit"><x-icon name="repeat" /> {{ $followed->isEmpty() ? 'Chercher mes comptes' : 'Mettre à jour maintenant' }}</button>
        </form>
    @endif

    @foreach ($banks as $key => $bank)
        @php $client = $bank['client']; $name = $client->name(); $error = $bank['error']; @endphp
        <section class="section bank-card" id="{{ $key }}">
            <div class="section-head">
                <h2>{{ $name }}</h2>
                @if (! $bank['configured'])
                    <span class="badge">pas relié</span>
                @elseif ($error)
                    <span class="badge badge-warning">{{ $error['refused'] ? 'clé refusée' : 'à vérifier' }}</span>
                @elseif ($bank['links']->whereNotNull('account_id')->isNotEmpty())
                    <span class="badge badge-success">en direct</span>
                @else
                    <span class="badge badge-info">compte à choisir</span>
                @endif
            </div>
            <div class="card">
                @if ($bank['configured'] && $error)
                    <div class="alert alert-warning">{{ $error['message'] }}
                        @if ($error['refused']) Les mises à jour automatiques sont en pause : corrigez la clé plus bas.@endif</div>
                    @if ($error['detail'])
                        <details class="import-report">
                            <summary class="small">Détails techniques (sans vos montants ni vos clés)</summary>
                            <textarea id="detail-{{ $key }}" readonly rows="4" spellcheck="false" aria-label="Détails techniques">{{ $name }} · {{ $error['detail'] }}</textarea>
                            <button class="btn btn-sm btn-secondary" type="button" data-copy="#detail-{{ $key }}" data-copied="Copié ✓"><x-icon name="copy" /> Copier les détails</button>
                        </details>
                    @endif
                @endif

                @foreach ($bank['links'] as $link)
                    @php $title = $link->name.($link->iban_end ? ' ····'.$link->iban_end : ''); @endphp
                    @if ($link->account)
                        <div class="bank-link">
                            <div class="money-row">
                                <a href="{{ route('accounts.show', $link->account) }}"><strong>{{ $link->account->name }}</strong></a>
                                <strong><x-money-amount :value="$balances[$link->id]" /></strong>
                            </div>
                            <p class="small muted">{{ $title }} · {{ $link->last_synced_at ? 'à jour '.$when($link->last_synced_at) : 'première mise à jour en attente' }}</p>
                            <details class="bank-more">
                                <summary class="small">Modifier</summary>
                                @unless ($client->givesBalance())
                                    <form method="POST" action="{{ route('banks.balance', $link) }}" class="bank-form">
                                        @csrf @method('PUT')
                                        <div class="field">
                                            <label for="balance-{{ $link->id }}">Solde affiché par {{ $name }} en ce moment (€)</label>
                                            <input id="balance-{{ $link->id }}" type="text" name="bank_balance" inputmode="decimal" placeholder="ex. 1 250,00" required>
                                        </div>
                                        <button class="btn btn-sm btn-secondary" type="submit">Corriger le solde</button>
                                    </form>
                                @endunless
                                <form method="POST" action="{{ route('banks.unlink', $link) }}" class="bank-form" data-confirm="Ne plus suivre ce compte en direct ?">
                                    @csrf @method('DELETE')
                                    <label class="check"><input type="checkbox" name="remove" value="1"> <span>Retirer aussi les opérations arrivées par ce lien <span class="muted small">(celles que vous aviez déjà notées restent)</span></span></label>
                                    <button class="btn btn-sm btn-danger" type="submit">Ne plus suivre ce compte</button>
                                </form>
                            </details>
                        </div>
                    @elseif ($bank['configured'] && ! ($error['refused'] ?? false))
                        <form method="POST" action="{{ route('banks.connect', $link) }}" class="bank-link bank-form" data-busy="Vos opérations arrivent… (jusqu'à une minute)">
                            @csrf
                            <strong>{{ $title }}</strong>
                            <div class="form-grid cols-2">
                                <div class="field">
                                    <label for="app-{{ $link->id }}">Mettre ses opérations dans</label>
                                    <select id="app-{{ $link->id }}" name="app_account" required>
                                        <option value="new">Un nouveau compte « {{ $name }} »</option>
                                        @foreach ($freeAccounts as $account)
                                            <option value="{{ $account->id }}">{{ $account->name }} ({{ $account->mixed ? 'perso + pro' : $account->scopeLabel() }})</option>
                                        @endforeach
                                    </select>
                                    <span class="hint">Vous aviez déjà mis des relevés de ce compte ? Choisissez-le : les opérations en commun sont reconnues, sans doublon.</span>
                                </div>
                                <div class="field">
                                    <label for="since-{{ $link->id }}">Reprendre</label>
                                    <select id="since-{{ $link->id }}" name="since">
                                        @foreach (\App\Http\Controllers\BankController::SINCE as $months => $label)
                                            <option value="{{ $months }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                @unless ($client->givesBalance())
                                    <div class="field">
                                        <label for="now-{{ $link->id }}">Solde affiché par {{ $name }} en ce moment (€)</label>
                                        <input id="now-{{ $link->id }}" type="text" name="bank_balance" inputmode="decimal" placeholder="ex. 1 250,00" required>
                                        <span class="hint">{{ $name }} ne donne pas le solde à l'app : je pars de celui-ci, puis chaque opération le fait bouger.</span>
                                    </div>
                                @endunless
                            </div>
                            <button class="btn" type="submit"><x-icon name="bank" /> Suivre ce compte en direct</button>
                        </form>
                    @endif
                @endforeach

                @if ($bank['configured'])
                    <details class="bank-more" @if ($error['refused'] ?? false) open @endif>
                        <summary class="small">Changer ou effacer la clé</summary>
                        @include('_bank-key')
                        <form method="POST" action="{{ route('banks.forget', $key) }}" data-confirm="Effacer la clé {{ $name }} ? Ses comptes ne seront plus suivis ; leurs opérations sont gardées.">
                            @csrf @method('DELETE')
                            <button class="link-btn small" type="submit">Effacer la clé {{ $name }} de l'app</button>
                        </form>
                    </details>
                @else
                    @include('_bank-key')
                    @if ($key === 'mypos')
                        <details class="bank-more">
                            <summary class="small">En attendant la validation de myPOS</summary>
                            <p class="small">Sur le site de myPOS, <strong>Comptes → Relevés → Télécharger</strong> en CSV, puis <a href="{{ route('import.create') }}">mettez le fichier ici</a>. Ces opérations seront reconnues ensuite, sans doublon.</p>
                            <p class="small">Autre essai possible, sans clé myPOS : dans Qonto, <strong>Compte pro → Comptes → Ajouter un compte → Compte externe</strong>, cherchez myPOS. S'il est dans leur liste, il arrivera ici avec la clé Qonto.</p>
                        </details>
                    @endif
                @endif
            </div>
        </section>
    @endforeach

    <section class="section bank-card" id="especes">
        <div class="section-head"><h2>Portefeuille espèces</h2>@if ($cash)<span class="badge badge-success">prêt</span>@endif</div>
        <div class="card">
            @if ($cash)
                <div class="bank-link">
                    <div class="money-row"><a href="{{ route('accounts.show', $cash) }}"><strong>{{ $cash->name }}</strong></a><strong><x-money-amount :value="$cashBalance" /></strong></div>
                    <p class="small muted">Chaque retrait au distributeur vu par vos banques en direct s'y ajoute tout seul. Ce que vous payez en espèces, aucune banque ne le voit : notez-le avec le bouton « + ».</p>
                </div>
            @else
                <p class="small muted">Aucune banque ne voit vos espèces. L'app y ajoute toute seule vos retraits au distributeur ; ce que vous payez en espèces se note avec le bouton « + ».</p>
                <form method="POST" action="{{ route('banks.cash') }}" class="bank-form">
                    @csrf
                    <div class="form-grid cols-2">
                        <div class="field">
                            <label for="cash_balance">Combien avez-vous dedans aujourd'hui (€) ?</label>
                            <input id="cash_balance" type="text" name="cash_balance" value="{{ old('cash_balance') }}" inputmode="decimal" placeholder="ex. 120,00">
                        </div>
                        <div class="field">
                            <label for="cash_scope">C'est de l'argent</label>
                            <select id="cash_scope" name="cash_scope">
                                @foreach (\App\Models\MoneyAccount::SCOPES as $scope => $label)
                                    <option value="{{ $scope }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <button class="btn" type="submit"><x-icon name="cash" /> Ajouter mon portefeuille</button>
                </form>
            @endif
        </div>
    </section>

    <p class="money-note">Une autre banque ? Son relevé se met toujours dans <a href="{{ route('import.create') }}">Relevés PDF</a>. Rien n'est compté deux fois : un paiement déjà venu de l'app de devis, une dépense fixe ou une ligne de relevé sont reconnus à leur montant et à leur date.</p>
@endsection
