{{-- $url: address of the receipt for whoever is looking; null = the payment has none. --}}
@if ($url)
    <a class="trip-text-link" href="{{ $url }}" target="_blank" rel="noopener noreferrer">Ver comprobante</a>
@endif
