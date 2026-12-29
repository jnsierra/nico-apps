<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $summary->trip->name }} · Gastos del {{ $summary->trip->kind->noun() }}</title>
    <link rel="stylesheet" href="{{ asset('trips.css') }}?v={{ \App\Providers\Filament\AppPanelProvider::TRIPS_CSS_VERSION }}">
</head>
<body class="trip-public">
    <main class="trip-summary">
        <header class="trip-header">
            <h1>{{ $summary->trip->name }}</h1>
            <p class="trip-muted">
                @if ($dates = \App\Modules\Trips\Filament\Resources\Trips\TripResource::dates($summary->trip))
                    {{ $dates }} ·
                @endif
                Gastos compartidos · solo lectura
            </p>
        </header>

        @include('trips._summary', ['summary' => $summary])

        @include('trips._expenses', ['summary' => $summary])

        <footer class="trip-muted trip-footer">Actualizado {{ now()->translatedFormat('j M Y, g:i a') }}</footer>
    </main>
</body>
</html>
