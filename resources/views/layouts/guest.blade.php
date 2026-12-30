@extends('layouts.base')

@section('body')
    <main class="guest">
        <div class="guest-box">
            <img src="{{ asset('icons/icon-192.png') }}" alt="" width="84" height="84">
            <h1>Argent</h1>
            <p class="muted">Vos comptes perso et pro</p>
            <div class="card">
                @if (session('status'))
                    <div class="alert alert-success" role="status">{{ session('status') }}</div>
                @endif
                @yield('content')
            </div>
        </div>
    </main>
@endsection
