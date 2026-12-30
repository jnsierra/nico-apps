<x-filament-panels::page>
    <div class="trip-summary">
        @include('accounts._crossing', ['crossing' => $crossing])
        @foreach ($summary->warnings as $warning)
            <p class="trip-notice"><span>{{ $warning }}</span></p>
        @endforeach

        @include('accounts._proposals', ['page' => $this])

        <dl class="trip-totals trip-totals-3">
            @foreach ($summary->totals as $total)
                <div class="trip-total">
                    <dt>{{ $total['label'] }}</dt>
                    <dd @class(['trip-plus' => $total['tone'] === 'plus', 'trip-minus' => $total['tone'] === 'minus'])>{{ $total['value'] }}</dd>
                </div>
            @endforeach
        </dl>

        <section class="trip-card">
            <h2>Cuentas de cada uno</h2>
            <p class="trip-muted">Lo que le toca a cada uno, lo que ya puso y cómo queda.</p>
            @if ($summary->rows)
                <ul class="trip-rows">
                    @foreach ($summary->rows as $row)
                        <li class="trip-row">
                            <div class="trip-row-main trip-row-stack">
                                <span>
                                    <strong>{{ $row['name'] }}</strong>
                                    @if (! $row['pays'])
                                        <span class="trip-tag trip-tag-wait">No paga</span>
                                    @endif
                                </span>
                                @foreach ($row['detail'] as $line)
                                    <span class="trip-muted">{{ $line }}</span>
                                @endforeach
                                @if ($row['link'])
                                    <span class="trip-moved">{{ $row['link'] }}</span>
                                @endif
                                @foreach ($row['moved'] as $line)
                                    <span class="trip-moved">{{ $line }}</span>
                                @endforeach
                            </div>
                            <div class="trip-row-side trip-row-stack">
                                <span class="trip-muted">Le toca</span>
                                <span class="trip-amount">{{ $row['due'] }}</span>
                                <span @class(['trip-tag', 'trip-tag-no' => $row['balance_cents'] < 0, 'trip-tag-wait' => $row['balance_cents'] > 0])>{{ $row['balance'] }}</span>
                                <span class="trip-row-actions">
                                    {{ ($this->editDinerAction)(['diner' => $row['id']]) }}
                                    {{-- Rendered straight in Blade, an action ignores its own visible(): check here. --}}
                                    @if (! $row['pays'] && $summary->ready)
                                        {{ ($this->coverAction)(['diner' => $row['id']]) }}
                                    @endif
                                </span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="trip-empty">Sin comensales todavía.</p>
            @endif
        </section>

        @if ($summary->bill->isItemized())
            <section class="trip-card">
                <h2>Ítems de la factura</h2>
                @if ($summary->items)
                    <ul class="trip-rows">
                        @foreach ($summary->items as $item)
                            <li class="trip-row">
                                <div class="trip-row-main trip-row-stack">
                                    <strong>{{ $item['description'] }}</strong>
                                    <span @class(['trip-muted' => ! $item['orphan'], 'trip-minus' => $item['orphan']])>{{ $item['owners'] }}</span>
                                </div>
                                <div class="trip-row-side">
                                    <span class="trip-amount">{{ $item['amount'] }}</span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="trip-empty">Todavía no hay ítems.</p>
                @endif
                <div class="trip-link-actions trip-card-foot">
                    <a class="trip-text-link" href="{{ $itemsUrl }}">Agregar o cambiar ítems</a>
                </div>
            </section>
        @endif

        @if ($summary->rows)
            <section class="trip-card">
                <h2>Pagos</h2>
                <p class="trip-muted">La plata que de verdad se movió: quién le pagó al restaurante (la reserva, el resto) y quién le devolvió a quién.</p>
                @if ($summary->payments)
                    <ul class="trip-rows">
                        @foreach ($summary->payments as $payment)
                            <li class="trip-row">
                                <div class="trip-row-main trip-row-stack">
                                    <strong>{{ $payment['text'] }}</strong>
                                    <span class="trip-muted">{{ $payment['about'] }}</span>
                                    @include('accounts._receipt', ['url' => \App\Support\Receipts::panelUrl($payment['receipt'])])
                                </div>
                                <div class="trip-row-side">
                                    <span class="trip-amount">{{ $payment['amount'] }}</span>
                                    @if (! $payment['crossed'])
                                        <span class="trip-row-actions">{{ ($this->removePaymentAction)(['payment' => $payment['id']]) }}</span>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="trip-empty">Todavía no hay pagos registrados.</p>
                @endif
                <div class="trip-link-actions trip-card-foot">
                    {{ ($this->payRestaurantAction)(['cents' => $summary->left ?: null]) }}
                    {{-- Rendered straight in Blade, an action ignores its own visible(): check here. --}}
                    @if (count($summary->rows) >= 2)
                        {{ $this->payDinerAction }}
                    @endif
                </div>
            </section>
        @endif

        @if ($summary->ready)
            <section class="trip-card">
                <h2>Quién le paga a quién</h2>
                @if ($summary->transfers)
                    <p class="trip-muted">Con estos pagos todos quedan a paz y salvo. Se recalcula con cada pago que registres.</p>
                    <ul class="trip-rows">
                        @foreach ($summary->transfers as $transfer)
                            <li class="trip-row">
                                <div class="trip-row-main">
                                    <strong>{{ $transfer['from'] }}</strong>
                                    <span class="trip-arrow" aria-hidden="true">→</span>
                                    <span class="trip-sr">le paga a</span>
                                    <strong>{{ $transfer['to'] }}</strong>
                                </div>
                                <div class="trip-row-side">
                                    <span class="trip-amount">{{ $transfer['amount'] }}</span>
                                    <span class="trip-row-actions">
                                        @if ($transfer['to_id'])
                                            {{ ($this->payDinerAction)(['line' => true, 'from' => $transfer['from_id'], 'to' => $transfer['to_id'], 'cents' => $transfer['cents']]) }}
                                        @else
                                            {{ ($this->payRestaurantAction)(['line' => true, 'from' => $transfer['from_id'], 'cents' => $transfer['cents']]) }}
                                        @endif
                                    </span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="trip-empty">Nadie le debe a nadie: todos a paz y salvo.</p>
                @endif
            </section>
        @endif

        @if (count(array_filter($summary->rows, fn ($row) => $row['pays'])) >= 2 || $summary->links)
            <section class="trip-card">
                <h2>Quién paga por quién</h2>
                <p class="trip-muted">Para cuando una persona pone la plata de varias. A cada una le sigue tocando lo suyo, y se lo debe a quien pagó por ella.</p>
                @if ($summary->links)
                    <ul class="trip-rows">
                        @foreach ($summary->links as $link)
                            <li class="trip-row">
                                <div class="trip-row-main">
                                    <span>{{ $link['text'] }}</span>
                                    @if (! $link['active'])
                                        <span class="trip-tag trip-tag-wait">Sin efecto</span>
                                    @endif
                                </div>
                                <div class="trip-row-side">
                                    <span class="trip-row-actions">{{ ($this->unlinkPayerAction)(['diner' => $link['id']]) }}</span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
                <div class="trip-link-actions">
                    {{ $this->linkPayerAction }}
                </div>
            </section>
        @endif

        <section class="trip-card">
            <h2>Quién cubre a quién</h2>
            <p class="trip-muted">Para invitar: alguien paga lo suyo y, además, toda o parte de la cuenta de otro (por ejemplo, el 50 %), que ya no la debe; también para decir quién paga lo de alguien que no paga. Uno o varios.</p>
            @if ($summary->covers)
                <ul class="trip-rows">
                    @foreach ($summary->covers as $cover)
                        <li class="trip-row">
                            <div class="trip-row-main">
                                <span>{{ $cover['text'] }}</span>
                                @if (! $cover['active'])
                                    <span class="trip-tag trip-tag-wait">Sin efecto</span>
                                @endif
                            </div>
                            <div class="trip-row-side">
                                @if ($cover['amount'])
                                    <span class="trip-amount">{{ $cover['amount'] }}</span>
                                @endif
                                <span class="trip-row-actions">{{ ($this->removeCoverAction)(['cover' => $cover['id']]) }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
            <div class="trip-link-actions">
                @if (count($summary->rows) >= 2)
                    {{ $this->coverAction }}
                @endif
            </div>
        </section>

        @if ($summary->ready)
            <section class="trip-card">
                <h2>Para enviar al grupo</h2>
                <div class="trip-share" x-data="{ copied: false }">
                    <textarea readonly rows="{{ substr_count($summary->text, "\n") + 1 }}" aria-label="Resumen de la cuenta" x-ref="text">{{ $summary->text }}</textarea>
                    <button type="button"
                        x-on:click="navigator.clipboard.writeText($refs.text.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                        x-text="copied ? 'Copiado' : 'Copiar'">Copiar</button>
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
