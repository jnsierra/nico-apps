<x-filament-panels::page>
    <div class="trip-summary">
        @if ($summary->empty)
            <p class="trip-notice">
                <span>Todavía no hay presupuesto ni gastos en {{ $summary->label }}. Empieza por las personas y el presupuesto mensual.</span>
                <a href="{{ $itemsUrl }}">Ir al presupuesto</a>
            </p>
        @endif

        @include('budget._summary', ['summary' => $summary, 'expensesUrl' => $expensesUrl, 'itemAction' => fn (int $id) => ($this->payItemAction)(['item' => $id])])
    </div>
</x-filament-panels::page>
