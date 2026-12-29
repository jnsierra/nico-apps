{{-- The trip's expenses, newest first. Shared by the read-only page and a participant's page. --}}
@if ($summary->expenses->isNotEmpty())
    <section class="trip-card">
        <h2>Gastos</h2>
        <ul class="trip-rows">
            @foreach ($summary->expenses as $expense)
                <li class="trip-row">
                    <div class="trip-row-main trip-row-stack">
                        <strong>{{ $expense->description }}</strong>
                        <span class="trip-muted">
                            {{ $expense->spent_on->translatedFormat('j M Y') }} · {{ $summary->trip->kind->categoryLabel($expense->category) }}
                            · pagó {{ $expense->payersLabel() }}
                        </span>
                    </div>
                    <div class="trip-row-side">
                        <span class="trip-amount">{{ \App\Support\Money::format(\App\Support\Money::toCents($expense->base_amount), $summary->trip->base_currency) }}</span>
                        @if ($expense->currency !== $summary->trip->base_currency)
                            <span class="trip-muted">{{ \App\Support\Money::format(\App\Support\Money::toCents($expense->amount), $expense->currency) }}</span>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif
