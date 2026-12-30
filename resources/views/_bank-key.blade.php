{{-- Clés d'une banque : où les trouver, puis où les coller. $client, $key : qonto|mypos, $name, $bank --}}
@include('_'.$key.'-help')
<form method="POST" action="{{ route('banks.key', $key) }}" class="bank-form" data-busy="Connexion à {{ $name }}…">
    @csrf
    <div class="form-grid cols-2">
        @foreach ($client->fields() as $field => $f)
            @isset($f['group'])<h3 class="span-2 bank-group">{{ $f['group'] }}</h3>@endisset
            <x-field :name="$key.'_'.$field" :label="$f['label']" :type="$f['secret'] ? 'password' : 'text'" maxlength="500" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" :placeholder="$f['placeholder'] ?? (isset($f['prefix']) ? $f['prefix'].'…' : '')" />
        @endforeach
    </div>
    <button class="btn" type="submit"><x-icon name="lock" /> {{ $bank['configured'] ? 'Enregistrer et réessayer' : 'Relier '.$name }}</button>
    <p class="money-note">{{ $bank['configured'] ? 'Laissez vide ce qui ne change pas. ' : '' }}Collez ces clés seulement ici, jamais dans un message. Elles sont gardées chiffrées sur votre serveur et ne sont plus jamais affichées.</p>
</form>
