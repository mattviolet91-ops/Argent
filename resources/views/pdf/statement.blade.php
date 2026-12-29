@php
    use App\Support\Money;
    $m = fn (int $cents, bool $signed = false) => str_replace("\u{202F}", "\u{00A0}", ($signed && $cents > 0 ? '+' : '').Money::format($cents));
    $title = 'Relevé de compte · '.$account->name;
@endphp
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
@include('pdf._style')
</head>
<body>
    <div class="foot">{{ $title }} · app Argent, le {{ now()->format('d/m/Y') }} · document personnel, pas celui de la banque</div>

    <div class="head">
        <h1>{{ $account->name }}</h1>
        <div class="sub">Relevé du {{ $from->format('d/m/Y') }} au {{ $to->format('d/m/Y') }} · {{ $account->kindLabel() }} · {{ $account->mixed ? 'Perso + pro' : $account->scopeLabel() }}</div>
    </div>

    <table class="kpis">
        <tr>
            <td><div class="label">Solde au départ</div><div class="value">{{ $m($open) }}</div></td>
            <td><div class="label">Entrées</div><div class="value pos">{{ $m($in, true) }}</div></td>
            <td><div class="label">Sorties</div><div class="value neg">{{ $m(-$out) }}</div></td>
            <td><div class="label">Solde au {{ $to->format('d/m/Y') }}</div><div class="value {{ $close < 0 ? 'neg' : '' }}">{{ $m($close) }}</div></td>
        </tr>
    </table>

    @if ($rows === [])
        <p class="muted">Aucun mouvement sur cette période.</p>
    @else
        <table>
            <thead><tr><th style="width:9%">Date</th><th>Opération</th><th class="num" style="width:14%">Débit</th><th class="num" style="width:14%">Crédit</th><th class="num" style="width:15%">Solde</th></tr></thead>
            @foreach ($rows as $row)
                @if ($row['month'])
                    <tr class="sep"><td colspan="2">{{ $row['month']['name'] }}</td><td class="num">{{ $row['month']['out'] ? $m($row['month']['out']) : '' }}</td><td class="num">{{ $row['month']['in'] ? $m($row['month']['in']) : '' }}</td><td></td></tr>
                @endif
                <tr>
                    <td>{{ $row['t']->occurred_on->format('d/m') }}</td>
                    <td>{{ $row['t']->label }}<div class="small muted">{{ implode(' · ', array_filter([$row['t']->isTransfer() ? 'Virement entre comptes' : $row['t']->category?->name, $account->mixed && ! $row['t']->isTransfer() ? ['perso' => 'Perso', 'pro' => 'Pro'][$row['t']->scope] ?? 'À classer' : null, $row['t']->tags->pluck('name')->implode(', ')])) }}</div></td>
                    <td class="num">{{ $row['t']->amount < 0 ? $m(-$row['t']->amount) : '' }}</td>
                    <td class="num pos">{{ $row['t']->amount >= 0 ? $m($row['t']->amount) : '' }}</td>
                    <td class="num {{ $row['balance'] < 0 ? 'neg' : 'muted' }}">{{ $m($row['balance']) }}</td>
                </tr>
            @endforeach
            <tr class="total"><td colspan="2">Total ({{ count($rows) }} opération{{ count($rows) > 1 ? 's' : '' }})</td><td class="num">{{ $m($out) }}</td><td class="num">{{ $m($in) }}</td><td class="num">{{ $m($close) }}</td></tr>
        </table>
    @endif
</body>
</html>
