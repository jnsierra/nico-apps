<x-filament-panels::page>
    <div class="trip-summary">
        @foreach ($accounts->problems as $problem)
            <p class="trip-notice">
                <span>{{ $problem }}</span>
                <a href="{{ $mappingUrl }}">Quién es quién por evento</a>
            </p>
        @endforeach
        @if ($crossing->isOpen())
            @foreach ($accounts->events as $event)
                @if ($event->pending)
                    <p class="trip-notice">
                        <span>{{ $event->name }} tiene movimientos por aprobar que todavía no cuentan. Revísalos antes de que todos paguen.</span>
                        <a href="{{ $event->url }}">Ver</a>
                    </p>
                @endif
            @endforeach
        @endif

        @include('accounts._proposals', ['page' => $this])

        <dl class="trip-totals trip-totals-3">
            <div class="trip-total"><dt>Eventos</dt><dd>{{ count($accounts->events) }}</dd></div>
            <div class="trip-total"><dt>Ya pagado</dt><dd>{{ $money($accounts->paid) }}</dd></div>
            <div class="trip-total"><dt>Por pagar</dt><dd>{{ $accounts->problems ? '—' : $money($accounts->pending()) }}</dd></div>
        </dl>

        @if ($crossing->isOpen())
            <section class="trip-card">
                <h2>Quién le paga a quién</h2>
                @if ($accounts->transfers)
                    <p class="trip-muted">Se calcula solo, con todos los eventos sumados. Con «Cambiar a quién» eliges a qué persona le paga cada uno.</p>
                    <ul class="trip-rows">
                        @foreach ($accounts->transfers as $line)
                            <li class="trip-row">
                                <div class="trip-row-main">
                                    <strong>{{ $names[$line['from']] }}</strong>
                                    <span class="trip-arrow" aria-hidden="true">→</span>
                                    <span class="trip-sr">le paga a</span>
                                    <strong>{{ $names[$line['to']] }}</strong>
                                    @if ($line['chosen'])
                                        <span class="trip-tag">Elegido</span>
                                    @endif
                                </div>
                                <div class="trip-row-side">
                                    <span class="trip-amount">{{ $money($line['cents']) }}</span>
                                    <span class="trip-row-actions">
                                        {{ ($this->registerPaymentAction)(['from' => $line['from'], 'to' => $line['to'], 'cents' => $line['cents']]) }}
                                        {{ ($this->chooseAction)(['from' => $line['from']]) }}
                                    </span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @elseif ($accounts->problems)
                    <p class="trip-empty">Sale cuando resuelvas lo de arriba.</p>
                @elseif ($accounts->isSettled())
                    <p>Nadie tiene que pagarle a nadie: los saldos se cancelan entre sí.</p>
                    {{ $this->closeCrossingAction }}
                @else
                    <p class="trip-empty">Este cruce ya no tiene eventos. Agrégalos con «Cambiar eventos».</p>
                @endif
            </section>
        @endif

        @if ($payments->isNotEmpty())
            <section class="trip-card">
                <h2>Pagos hechos</h2>
                <ul class="trip-rows">
                    @foreach ($payments as $payment)
                        <li class="trip-row">
                            <div class="trip-row-main trip-row-stack">
                                <strong>{{ $names[$payment->from_person_id] }} le pagó a {{ $names[$payment->to_person_id] }}</strong>
                                <span class="trip-muted">{{ $payment->paid_on->translatedFormat('j M Y') }}{{ $payment->note ? ' · '.$payment->note : '' }}</span>
                                @include('accounts._receipt', ['url' => \App\Support\Receipts::panelUrl($payment->receipt)])
                            </div>
                            <div class="trip-row-side">
                                <span class="trip-amount">{{ $money(\App\Support\Money::toCents($payment->amount)) }}</span>
                                {{-- Rendered straight in Blade, an action ignores its own visible(): check here. --}}
                                @if ($crossing->isOpen())
                                    <span class="trip-row-actions">{{ ($this->removePaymentAction)(['payment' => $payment->id]) }}</span>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="trip-card">
            <h2>De dónde sale el saldo de cada uno</h2>
            <p class="trip-muted">{{ $crossing->isOpen() ? 'Lo que cada quien debe o le deben en cada evento.' : 'Lo que se saldó en cada evento al cerrar.' }}</p>
            <ul class="trip-rows">
                @foreach ($accounts->parts as $person => $parts)
                    <li class="trip-row">
                        <div class="trip-row-main trip-row-stack">
                            <strong>{{ $names[$person] ?? '—' }}</strong>
                            @foreach (array_filter($parts) as $key => $cents)
                                <span class="trip-muted">{{ $accounts->events[$key]->name }}: {{ $cents > 0 ? 'le deben' : 'debe' }} {{ $money(abs($cents)) }}</span>
                            @endforeach
                        </div>
                        <div class="trip-row-side">
                            @php($sum = array_sum($parts))
                            @if ($sum > 0)
                                <span class="trip-amount trip-plus">Le deben {{ $money($sum) }}</span>
                            @elseif ($sum < 0)
                                <span class="trip-amount trip-minus">Debe {{ $money(-$sum) }}</span>
                            @else
                                <span class="trip-amount trip-muted">A paz y salvo</span>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>

        <section class="trip-card">
            <h2>Eventos</h2>
            <ul class="trip-rows">
                @foreach ($accounts->events as $event)
                    <li class="trip-row">
                        <div class="trip-row-main trip-row-stack">
                            <a class="trip-text-link" href="{{ $event->url }}">{{ $event->name }}</a>
                            <span class="trip-muted">{{ $event->about() }}</span>
                        </div>
                        <div class="trip-row-side">
                            <span @class(['trip-tag', 'trip-tag-wait' => ! $event->isSettled()])>{{ $event->isSettled() ? 'En ceros' : 'Con saldos' }}</span>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    </div>
</x-filament-panels::page>
