{{--
    One person's account across every event. $general: App\Support\Accounts\GeneralAccount.
    $current: key ("trip:5") of the event whose page this is in; null on the person's own page, which
    also lists the events that are already at zero.
    $payUrl, $withdrawUrl(key), $receiptUrl(name): addresses under the link this is shown in.
--}}
@php($current ??= null)
@php($others = array_filter($general->events, fn ($event) => $current === null || ($event['key'] !== $current && $event['cents'] !== 0)))

{{-- What is of the event of this page is already above, in its own sections. --}}
@php($lines = array_filter($general->lines, fn ($line) => $line['target'] !== $current))
@php($reports = array_filter($general->reports, fn ($report) => $report['target'] !== $current))
@php($problems = $errors->getBag('general'))

<section class="trip-card" id="general">
    <h2>Tu cuenta general</h2>
    <p class="trip-muted">Lo que debes y lo que te deben, sumando todos tus eventos{{ $current ? ', incluido este' : '' }}.</p>
    @foreach ($general->totals as $total)
        @if ($total['cents'] < 0)
            <p class="trip-balance trip-minus">Debes {{ $total['amount'] }}</p>
        @elseif ($total['cents'] > 0)
            <p class="trip-balance trip-plus">Te deben {{ $total['amount'] }}</p>
        @else
            <p class="trip-balance">Estás a paz y salvo</p>
        @endif
    @endforeach

    @if ($problems->any())
        <ul class="trip-errors" role="alert">
            @foreach ($problems->all() as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif

    @if ($lines)
        <h3>Para quedar en ceros en todo</h3>
        <ul class="trip-rows">
            @foreach ($lines as $line)
                <li class="trip-row">
                    <div class="trip-row-main trip-row-stack">
                        @if ($line['out'])
                            <span>Le pagas a <strong>{{ $line['other'] }}</strong></span>
                        @else
                            <span><strong>{{ $line['other'] }}</strong> te paga</span>
                        @endif
                        <span class="trip-muted">{{ $line['about'] }}</span>
                    </div>
                    <div class="trip-row-side">
                        @if ($line['notice'])
                            <span class="trip-tag trip-tag-wait">Aviso enviado · por aprobar</span>
                        @endif
                        <span class="trip-amount">{{ $line['amount'] }}</span>
                    </div>
                    @if ($line['payable'] && ! $line['notice'])
                        @include('accounts._pay_form', [
                            'action' => $payUrl,
                            'currency' => $line['currency'],
                            'amount' => $line['plain'],
                            'line' => ['line', $line['key']],
                            'retry' => $problems->any() && old('line') === $line['key'],
                        ])
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if ($reports)
        <h3>Pagos enviados y comprobantes</h3>
        <ul class="trip-rows">
            @foreach ($reports as $report)
                <li class="trip-row">
                    <div class="trip-row-main trip-row-stack">
                        <strong>{{ $report['title'] }}</strong>
                        <span class="trip-muted">{{ $report['detail'] }}</span>
                        @if ($report['note'])
                            <span class="trip-muted">Motivo: {{ $report['note'] }}</span>
                        @endif
                        @include('accounts._receipt', ['url' => $receiptUrl($report['receipt'])])
                    </div>
                    <div class="trip-row-side">
                        <span class="trip-amount">{{ $report['amount'] }}</span>
                        @if ($report['status'] === 'pending')
                            <span class="trip-tag trip-tag-wait">Por aprobar</span>
                        @elseif ($report['status'] === 'rejected')
                            <span class="trip-tag trip-tag-no">No aprobado</span>
                        @else
                            <span class="trip-tag">Aprobado</span>
                        @endif
                        @if ($report['key'])
                            <form method="post" action="{{ $withdrawUrl($report['key']) }}">
                                <button type="submit" class="trip-button trip-button-quiet">Retirar</button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    <h3>{{ $current ? 'Tus otros eventos' : 'Tus eventos' }}</h3>
    @if ($others)
        <ul class="trip-rows">
            @foreach ($others as $event)
                <li class="trip-row">
                    <div class="trip-row-main trip-row-stack">
                        <strong>{{ $event['name'] }}</strong>
                        <span class="trip-muted">{{ $event['about'] }}</span>
                        <span class="trip-muted">{{ $event['detail'] }}</span>
                        @if ($event['crossing'])
                            <span class="trip-moved">Se paga en «{{ $event['crossing'] }}»</span>
                        @endif
                    </div>
                    <div class="trip-row-side">
                        @if ($event['cents'] < 0)
                            <span class="trip-amount trip-minus">Debes {{ $event['amount'] }}</span>
                        @elseif ($event['cents'] > 0)
                            <span class="trip-amount trip-plus">Te deben {{ $event['amount'] }}</span>
                        @else
                            <span class="trip-amount trip-muted">A paz y salvo</span>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @else
        <p class="trip-empty">{{ $current ? 'No tienes saldos en otros eventos.' : 'Todavía no estás en ningún evento.' }}</p>
    @endif

    @if ($general->payments)
        <h3>Pagos del cruce</h3>
        <ul class="trip-rows">
            @foreach ($general->payments as $payment)
                <li class="trip-row">
                    <div class="trip-row-main trip-row-stack">
                        <strong>{{ $payment['title'] }}</strong>
                        <span class="trip-muted">{{ $payment['detail'] }}</span>
                        @include('accounts._receipt', ['url' => $receiptUrl($payment['receipt'])])
                    </div>
                    <div class="trip-row-side"><span class="trip-amount">{{ $payment['amount'] }}</span></div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
