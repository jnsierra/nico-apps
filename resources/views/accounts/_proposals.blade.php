{{-- In the panel: payments sent from people's links, waiting for the owner. $page uses ReviewsPayments. --}}
@if ($proposals->isNotEmpty())
    <section class="trip-card" id="por-aprobar">
        <h2>Pagos por aprobar</h2>
        <p class="trip-muted">Los enviaron desde sus enlaces. No cuentan hasta que los apruebes.</p>
        <ul class="trip-rows">
            @foreach ($proposals as $proposal)
                <li class="trip-row">
                    <div class="trip-row-main trip-row-stack">
                        <strong>{{ $proposalNames[$proposal->from_id] ?? '—' }} dice que le pagó a {{ $proposalNames[$proposal->to_id] ?? '—' }}</strong>
                        <span class="trip-muted">{{ $proposal->happened_on->translatedFormat('j M Y') }}{{ $proposal->notes ? ' · '.$proposal->notes : '' }}</span>
                        @include('accounts._receipt', ['url' => \App\Support\Receipts::panelUrl($proposal->receipt)])
                    </div>
                    <div class="trip-row-side">
                        <span class="trip-amount">{{ $proposalMoney($proposal) }}</span>
                        <span class="trip-row-actions">
                            {{ ($page->approvePaymentAction)(['proposal' => $proposal->id]) }}
                            {{ ($page->rejectPaymentAction)(['proposal' => $proposal->id]) }}
                        </span>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif
