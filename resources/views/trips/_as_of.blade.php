{{-- The accounts at a chosen date, in the panel. $accountAsOf: App\Modules\Trips\Support\AccountAsOf. --}}
<section class="trip-card" id="corte">
    <h2>Estado de cuenta por fecha</h2>
    <p class="trip-muted">Elige una fecha y mira quién estaba al día. Cuentan los gastos y pagos con fecha hasta ese día.</p>
    <label class="trip-field trip-as-of">
        <span>Fecha</span>
        <input type="date" wire:model.live.debounce.500ms="asOf" min="2000-01-01" max="2099-12-31">
    </label>
    @if ($accountAsOf->empty)
        <p class="trip-empty">No había gastos ni pagos registrados hasta el {{ $accountAsOf->day }}.</p>
    @else
        <p class="trip-verdict" role="status">
            @if ($accountAsOf->debtors === 0)
                <span class="trip-plus">Al {{ $accountAsOf->day }} todos estaban al día.</span>
            @else
                <span class="trip-minus">Al {{ $accountAsOf->day }} {{ $accountAsOf->debtors === 1 ? 'debía 1 persona' : "debían {$accountAsOf->debtors} personas" }}: {{ $accountAsOf->owed }}</span>
            @endif
        </p>
        <ul class="trip-rows">
            @foreach ($accountAsOf->people as $row)
                <li class="trip-row">
                    <div class="trip-row-main"><strong>{{ $row['name'] }}</strong></div>
                    <div class="trip-row-side">
                        @if ($row['cents'] > 0)
                            <span class="trip-amount trip-plus">Le debían {{ $row['amount'] }}</span>
                        @elseif ($row['cents'] < 0)
                            <span class="trip-amount trip-minus">Debía {{ $row['amount'] }}</span>
                        @else
                            <span class="trip-amount trip-muted">Al día</span>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($accountAsOf->transfers)
            <h3>Lo que faltaba por pagar ese día</h3>
            <ul class="trip-rows">
                @foreach ($accountAsOf->transfers as $transfer)
                    <li class="trip-row">
                        <div class="trip-row-main">
                            <span>{{ $transfer['from'] }}</span>
                            <span class="trip-arrow" aria-hidden="true">→</span>
                            <span class="trip-sr">le debía a</span>
                            <span>{{ $transfer['to'] }}</span>
                        </div>
                        <div class="trip-row-side"><span class="trip-amount">{{ $transfer['amount'] }}</span></div>
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</section>
