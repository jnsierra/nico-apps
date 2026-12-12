<x-filament-panels::page>
    <div class="trip-summary">
        @if ($summary->warning)
            <p class="trip-notice"><span>{{ $summary->warning }}</span></p>
        @endif

        <dl class="trip-totals">
            @foreach ($summary->totals as $total)
                <div class="trip-total">
                    <dt>{{ $total['label'] }}</dt>
                    <dd>{{ $total['value'] }}</dd>
                </div>
            @endforeach
        </dl>

        <section class="trip-card">
            <h2>Cuánto paga cada uno</h2>
            @if ($summary->rows)
                <ul class="trip-rows">
                    @foreach ($summary->rows as $row)
                        <li class="trip-row">
                            <div class="trip-row-main trip-row-stack">
                                <span>
                                    <strong>{{ $row['name'] }}</strong>
                                    @if (! $row['pays'])
                                        <span class="trip-tag trip-tag-wait">No paga</span>
                                    @elseif ($row['has_paid'])
                                        <span class="trip-tag">Ya pagó</span>
                                    @endif
                                </span>
                                @foreach ($row['detail'] as $line)
                                    <span class="trip-muted">{{ $line }}</span>
                                @endforeach
                            </div>
                            <div class="trip-row-side">
                                <span class="trip-amount">{{ $row['due'] }}</span>
                                {{-- Rendered straight in Blade, an action ignores its own visible(): check here. --}}
                                @if ($row['due_cents'] > 0)
                                    <span class="trip-row-actions">
                                        {{ ($this->togglePaidAction)(['diner' => $row['id'], 'paid' => $row['has_paid']]) }}
                                    </span>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="trip-empty">Sin comensales todavía.</p>
            @endif
        </section>

        <section class="trip-card">
            <h2>Quién cubre a quién</h2>
            <p class="trip-muted">Para cuando alguien paga su cupo y, además, toda o parte de la cuenta de otro (por ejemplo, el 50 %).</p>
            @if ($summary->covers)
                <ul class="trip-rows">
                    @foreach ($summary->covers as $cover)
                        <li class="trip-row">
                            <div class="trip-row-main">
                                <span>{{ $cover['text'] }}</span>
                                @if (! $cover['active'])
                                    <span class="trip-tag trip-tag-wait">Sin efecto: uno de los dos no paga</span>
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

        @if (! $summary->warning)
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
