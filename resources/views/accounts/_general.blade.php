{{--
    One person's account across every event. $general: App\Support\Accounts\GeneralAccount.
    $current: key ("trip:5") of the event whose page this is in; null on the person's own page, which
    also lists the events that are already at zero.
--}}
@php($current ??= null)
@php($others = array_filter($general->events, fn ($event) => $current === null || ($event['key'] !== $current && $event['cents'] !== 0)))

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

    @if ($general->lines)
        <h3>Para quedar en ceros en todo</h3>
        <ul class="trip-rows">
            @foreach ($general->lines as $line)
                <li class="trip-row">
                    <div class="trip-row-main trip-row-stack">
                        @if ($line['out'])
                            <span>Le pagas a <strong>{{ $line['other'] }}</strong></span>
                        @else
                            <span><strong>{{ $line['other'] }}</strong> te paga</span>
                        @endif
                        <span class="trip-muted">{{ $line['crossing'] }}</span>
                    </div>
                    <div class="trip-row-side"><span class="trip-amount">{{ $line['amount'] }}</span></div>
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
                    </div>
                    <div class="trip-row-side"><span class="trip-amount">{{ $payment['amount'] }}</span></div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
