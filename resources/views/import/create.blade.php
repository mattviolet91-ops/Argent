@extends('layouts.app', ['title' => 'Relevés PDF'])

@section('content')
    <div class="page-head">
        <div>
            <h1>Mettre un relevé de compte</h1>
            <p>Le PDF que votre banque vous envoie chaque mois : l'app lit toutes les opérations, contrôle le total avec le solde du relevé, et vous les classez en perso ou pro.</p>
        </div>
    </div>
    @include('_nav')

    <form method="POST" action="{{ route('import.preview') }}" enctype="multipart/form-data" class="card" data-busy="Lecture du fichier…">
        @csrf
        <div class="form-grid cols-2">
            <div class="field @error('account_id') has-error @enderror">
                <label for="account_id">Dans quel compte ?</label>
                <select id="account_id" name="account_id" required>
                    @foreach ($accountOptions as $account)
                        <option value="{{ $account->id }}" @selected((string) old('account_id', request()->integer('compte')) === (string) $account->id)>{{ $account->name }} ({{ $account->mixed ? 'perso + pro' : $account->scopeLabel() }})</option>
                    @endforeach
                </select>
                @error('account_id')<span class="error">{{ $message }}</span>@enderror
                <a class="add-account" href="{{ route('accounts.index', ['ajouter' => 1, 'retour' => 'releve']) }}#ajouter"><x-icon name="plus" /> Ajouter un compte</a>
            </div>
            <div class="field @error('file') has-error @enderror @error('files_count') has-error @enderror">
                <label for="files">Vos relevés <span class="muted small">(plusieurs mois d'un coup si vous voulez)</span></label>
                <div class="file-pick" data-file-pick>
                    <x-icon name="file" />
                    <strong data-file-title>Choisir le fichier</strong>
                    <span class="small muted" data-file-names>PDF, CSV ou OFX de la banque</span>
                    <input id="files" type="file" name="files[]" accept=".pdf,.csv,.txt,.ofx,.qfx,application/pdf,text/csv" multiple required>
                </div>
                @error('file')<span class="error">{{ $message }}</span>@enderror
                @error('files_count')<span class="error">{{ $message }}</span>@enderror
                @error('files.*')<span class="error">{{ $message }}</span>@enderror
            </div>
        </div>
        <details class="import-password" @if (session('import_issue') === 'password') open @endif>
            <summary class="small">Le PDF demande un mot de passe ?</summary>
            <div class="field">
                <label for="pdf_password">Mot de passe du relevé <span class="muted small">(seulement pour le lire, il n'est pas gardé)</span></label>
                <input id="pdf_password" type="password" name="pdf_password" maxlength="100" autocomplete="off">
            </div>
        </details>
        <div class="form-actions"><button class="btn" type="submit"><x-icon name="upload" /> Lire le relevé</button></div>
        <p class="money-note">Rien n'est enregistré avant d'avoir vérifié l'aperçu. Le fichier n'est pas gardé.</p>
        @if (session('import_report'))
            <details class="import-report">
                <summary class="small">Détails techniques (sans vos montants ni libellés)</summary>
                <textarea id="import-report" readonly rows="8" spellcheck="false" aria-label="Détails techniques">{{ session('import_report') }}</textarea>
                <button class="btn btn-sm btn-secondary" type="button" data-copy="#import-report" data-copied="Copié ✓"><x-icon name="copy" /> Copier les détails</button>
            </details>
        @endif
    </form>

    @error('undo')<div class="alert alert-error">{{ $message }}</div>@enderror
    @if ($batches->isNotEmpty())
        <section class="section">
            <div class="section-head"><h2>Derniers imports</h2></div>
            <div class="card">
                <ul class="list import-batches">
                    @foreach ($batches as $batch)
                        <li class="list-item">
                            <span class="list-main"><strong>{{ $batch['account'] }}</strong>
                                <span class="muted small">{{ $batch['at']->format('d/m à H:i') }} · {{ count($batch['ids']) }} opération{{ count($batch['ids']) > 1 ? 's' : '' }}</span>
                                <span class="small"><x-money-amount :value="$batch['in']" /> · <x-money-amount :value="$batch['out']" /></span></span>
                            <form method="POST" action="{{ route('import.undo') }}" data-confirm="Annuler cet import ? Ses {{ count($batch['ids']) }} opérations seront retirées de l'app, avec leurs justificatifs.">
                                @csrf @method('DELETE')
                                <input type="hidden" name="import" value="{{ $batch['id'] }}">
                                <button class="btn btn-sm btn-secondary" type="submit">Annuler</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif

    <section class="section">
        <div class="section-head"><h2>Où trouver le fichier ?</h2></div>
        <div class="card">
            <ol class="howto-list">
                <li><strong>Le plus simple :</strong> dans l'app de votre banque, ouvrez « Relevés » (ou « Documents ») et enregistrez le relevé PDF du mois dans Fichiers. Ici, choisissez-le (plusieurs mois d'un coup si vous voulez). Les relevés protégés par la banque se lisent aussi.</li>
                <li><strong>Encore plus fiable :</strong> sur le site de la banque, « Télécharger » ou « Exporter » les opérations au format <strong>CSV</strong> (« Excel / tableur ») ou <strong>OFX</strong> (« Money »).</li>
            </ol>
            <p class="money-note">Les opérations déjà importées sont écartées toutes seules (même si deux relevés se recouvrent), et celles qui ressemblent à un paiement des devis déjà noté sont décochées. Vos catégories et vos choix perso / pro sont retenus pour les prochains imports.
                Un compte où vous payez du perso <strong>et</strong> du pro ? Cochez « Compte mixte » sur ce compte (Comptes → le compte → Modifier).</p>
        </div>
    </section>
@endsection
