{{-- Les pages de la section affichée, en pastilles (le menu complet est dans « Plus »). --}}
<nav class="section-tabs" aria-label="Pages de la section">
    @foreach (\App\Support\Nav::current() as [$route, $label, $icon, $pattern])
        <a href="{{ route($route) }}" class="{{ request()->routeIs($pattern) ? 'is-active' : '' }}" @if (request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
