{{-- In the panel page of an event: the open crossing it is in, if any. $crossing: GeneralAccounts::openCrossing(). --}}
@if ($crossing)
    <p class="trip-notice">
        <span>Está en el cruce «{{ $crossing['name'] }}». Registra allá los pagos: esto queda en ceros cuando todos hayan pagado.</span>
        <a href="{{ $crossing['url'] }}">Ver el cruce</a>
    </p>
@endif
