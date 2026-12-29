{{--
    Totals, transfers, balances and categories of a trip. Shared by the panel (settlement page) and the
    read-only page. $summary: App\Modules\Trips\Support\TripSummary. $page: the Livewire page when the
    viewer can register payments, null on the read-only page.
--}}
@php($page ??= null)
{{-- $highlight: id of the participant looking at their own page, to mark their row. --}}
@php($highlight ??= null)

<dl class="trip-totals">
    @foreach ($summary->totals as $total)
        <div class="trip-total">
            <dt>{{ $total['label'] }}</dt>
            <dd>{{ $total['value'] }}</dd>
        </div>
    @endforeach
</dl>

<section class="trip-card">
    <h2>Quién le paga a quién</h2>
    @if ($page && $summary->transfers)
        <p class="trip-muted">Se calcula solo. Con «Ajustar» cambias una línea{{ $summary->hasTable ? '; con «Editar tabla», todas a la vez' : '' }}. Lo demás se recalcula.</p>
        <div class="trip-card-actions">
            {{-- Rendered straight in Blade, an action ignores its own visible(): check here. --}}
            @if ($summary->hasTable)
                {{ $page->editTableAction }}
            @endif
            @if ($summary->hasAdjustments)
                {{ $page->resetAllTransfersAction }}
            @endif
        </div>
    @endif
    @if ($summary->transfers)
        <ul class="trip-rows">
            @foreach ($summary->transfers as $transfer)
                <li class="trip-row">
                    <div class="trip-row-main">
                        <strong>{{ $transfer['from'] }}</strong>
                        <span class="trip-arrow" aria-hidden="true">→</span>
                        <span class="trip-sr">le paga a</span>
                        <strong>{{ $transfer['to'] }}</strong>
                        @if ($page && $transfer['fixed'])
                            <span class="trip-tag">Ajustado</span>
                        @endif
                        @if ($page && $transfer['notice'])
                            <span class="trip-tag trip-tag-wait">Aviso de pago por aprobar</span>
                        @endif
                    </div>
                    <div class="trip-row-side">
                        <span class="trip-amount">{{ $transfer['amount'] }}</span>
                        @if ($page)
                            @php($arguments = ['from' => $transfer['from_id'], 'to' => $transfer['to_id'], 'cents' => $transfer['cents']] + ($transfer['fixed'] ? ['transfer' => $transfer['id']] : []))
                            <span class="trip-row-actions">
                                {{ ($page->registerPaymentAction)($arguments) }}
                                {{ ($page->adjustTransferAction)($arguments) }}
                                @if ($transfer['fixed'])
                                    {{ ($page->resetTransferAction)($arguments) }}
                                @endif
                            </span>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @elseif ($summary->expenses->isEmpty())
        <p class="trip-empty">Todavía no hay gastos registrados.</p>
    @else
        <p class="trip-empty">Todos están a paz y salvo.</p>
    @endif
</section>

<section class="trip-card">
    <h2>Saldo de cada uno</h2>
    @if ($summary->balances)
        <ul class="trip-rows">
            @foreach ($summary->balances as $row)
                <li @class(['trip-row', 'trip-row-me' => $highlight === $row['id']])>
                    <div class="trip-row-main trip-row-stack">
                        <span>
                            <strong>{{ $row['name'] }}</strong>
                            @if ($highlight === $row['id'])
                                <span class="trip-tag">Tú</span>
                            @endif
                        </span>
                        <span class="trip-muted">
                            {{ $row['weight'] }} {{ $row['weight'] === '1' ? 'persona' : 'personas' }}
                            · pagó {{ $row['paid'] }} · le corresponde {{ $row['share'] }}
                            @if ($summary->hasPayments)
                                · pagos {{ $row['settled'] }}
                            @endif
                        </span>
                        @if ($row['link'])
                            <span class="trip-moved">{{ $row['link'] }}</span>
                        @endif
                    </div>
                    <div class="trip-row-side">
                        @if ($row['cents'] > 0)
                            <span class="trip-amount trip-plus">Le deben {{ $row['balance'] }}</span>
                        @elseif ($row['cents'] < 0)
                            <span class="trip-amount trip-minus">Debe {{ ltrim($row['balance'], '−') }}</span>
                        @else
                            <span class="trip-amount trip-muted">A paz y salvo</span>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @else
        <p class="trip-empty">El {{ $summary->trip->kind->noun() }} todavía no tiene participantes.</p>
    @endif
</section>

{{-- Only in the panel: a participant's page has its own, about them alone. --}}
@if ($page && isset($accountAsOf))
    @include('trips._as_of', ['accountAsOf' => $accountAsOf])
@endif

@if ($summary->fund)
    <section class="trip-card">
        <h2>{{ $summary->fund['name'] }}</h2>
        <ul class="trip-rows">
            <li class="trip-row">
                <div class="trip-row-main trip-row-stack">
                    <strong>{{ $summary->fund['cents'] >= 0 ? 'En caja' : 'Le falta plata' }}</strong>
                    <span class="trip-muted">Gastado desde el fondo: {{ $summary->fund['spent'] }}</span>
                </div>
                <div class="trip-row-side">
                    <span class="trip-amount {{ $summary->fund['cents'] < 0 ? 'trip-minus' : '' }}">{{ $summary->fund['cash'] }}</span>
                </div>
            </li>
            @foreach ($summary->fund['contributions'] as $contribution)
                <li class="trip-row">
                    <div class="trip-row-main"><span>Aportó {{ $contribution['name'] }}</span></div>
                    <div class="trip-row-side"><span class="trip-amount">{{ $contribution['amount'] }}</span></div>
                </li>
            @endforeach
        </ul>
        @if (! $summary->fund['contributions'])
            <p class="trip-empty">Todavía nadie ha aportado.</p>
        @endif
    </section>
@endif

@if ($summary->categories)
    <section class="trip-card">
        <h2>En qué se fue la plata</h2>
        <ul class="trip-rows">
            @foreach ($summary->categories as $category)
                <li class="trip-row trip-category">
                    <div class="trip-row-main trip-row-stack">
                        <span>{{ $category['label'] }}</span>
                        <span class="trip-bar" aria-hidden="true"><span style="width: {{ $category['percent'] }}%"></span></span>
                    </div>
                    <div class="trip-row-side">
                        <span class="trip-amount">{{ $category['amount'] }}</span>
                        <span class="trip-muted trip-percent">{{ $category['percent'] }} %</span>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif
