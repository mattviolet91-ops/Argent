{{-- Clés d'une banque : où les trouver, puis où les coller. $key : qonto|mypos, $name --}}
@if ($key === 'qonto')
    <ol class="howto-list small">
        <li>Sur un ordinateur (ou dans Safari), ouvrez <a href="https://app.qonto.com" target="_blank" rel="noopener">app.qonto.com</a> et connectez-vous.</li>
        <li>Allez dans <strong>Intégrations et partenariats</strong>, puis <strong>Clé API</strong>. S'il n'y en a pas encore, touchez « Générer ».</li>
        <li>Recopiez ici l'<strong>identifiant</strong> et la <strong>clé secrète</strong>.</li>
    </ol>
@else
    <ol class="howto-list small">
        <li>Sur un ordinateur (ou dans Safari), connectez-vous à votre <strong>compte myPOS</strong> sur <a href="https://www.mypos.com" target="_blank" rel="noopener">mypos.com</a>.</li>
        <li>Cherchez la rubrique <strong>API</strong> et créez des identifiants : myPOS vous donne un <strong>Client ID</strong> et un <strong>Client Secret</strong>.</li>
        <li>Recopiez-les ici.</li>
    </ol>
    <p class="small muted">Pas de rubrique API dans votre compte ? myPOS change en ce moment sa façon de donner ces accès : demandez à leur assistance « des identifiants REST API pour lire mes transactions ». En attendant, « Télécharger » en CSV dans Comptes → Relevés, puis <a href="{{ route('import.create', $bank['links']->first()?->account_id ? ['compte' => $bank['links']->first()->account_id] : []) }}">mettez le fichier ici</a>.</p>
@endif
<form method="POST" action="{{ route('banks.key', $key) }}" class="bank-form" data-busy="Connexion à {{ $name }}…">
    @csrf
    <div class="form-grid cols-2">
        <x-field :name="$key.'_login'" :label="$key === 'qonto' ? 'Identifiant' : 'Client ID'" required maxlength="300" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" :placeholder="$key === 'qonto' ? 'ex. mon-entreprise-1234' : ''" />
        <x-field :name="$key.'_secret'" :label="$key === 'qonto' ? 'Clé secrète' : 'Client Secret'" type="password" maxlength="500" autocomplete="off" />
    </div>
    <button class="btn" type="submit"><x-icon name="lock" /> Relier {{ $name }}</button>
    <p class="money-note">Collez ces clés seulement ici, jamais dans un message. Elles sont gardées chiffrées sur votre serveur et ne sont plus jamais affichées.</p>
</form>
