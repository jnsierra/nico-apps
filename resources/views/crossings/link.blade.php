<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Cuentas de {{ $general->name }}</title>
    <link rel="stylesheet" href="{{ asset('trips.css') }}?v={{ \App\Providers\Filament\AppPanelProvider::TRIPS_CSS_VERSION }}">
</head>
<body class="trip-public">
    <main class="trip-summary">
        <p class="trip-whose">
            <span>Estas son las cuentas de</span>
            <strong>{{ $general->name }}</strong>
        </p>
        @if (session('status'))
            <p class="trip-flash" role="status">{{ session('status') }}</p>
        @endif
        @include('accounts._general', [
            'general' => $general, 'current' => null,
            'payUrl' => route('crossings.link.payment', $token),
            'withdrawUrl' => fn (string $key): string => route('crossings.link.withdraw', [$token, $key]),
            'receiptUrl' => fn (?string $name): ?string => $name ? route('crossings.link.receipt', [$token, $name]) : null,
        ])
        <footer class="trip-muted trip-footer">Actualizado {{ now()->translatedFormat('j M Y, g:i a') }}</footer>
    </main>
</body>
</html>
