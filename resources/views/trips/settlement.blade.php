<x-filament-panels::page>
    <div class="trip-summary">
        @include('accounts._crossing', ['crossing' => $crossing])
        @if ($summary->pendingProposals)
            <p class="trip-notice">
                <span>{{ $summary->pendingProposals === 1 ? 'Hay 1 movimiento enviado por un participante' : "Hay {$summary->pendingProposals} movimientos enviados por participantes" }} por aprobar. Todavía no está en las cuentas.</span>
                <a href="{{ \App\Modules\Trips\Filament\Resources\Trips\Pages\EditTrip::getUrl(['record' => $summary->trip, 'relation' => \App\Modules\Trips\Filament\Resources\Trips\Pages\EditTrip::PROPOSALS_TAB]) }}">Revisar</a>
            </p>
        @endif
        @include('trips._summary', ['summary' => $summary, 'page' => $this, 'accountAsOf' => $accountAsOf])

        <section class="trip-card">
            <h2>Enlace de solo lectura</h2>
            @if ($url = $summary->trip->shareUrl())
                <p class="trip-muted">Quien tenga este enlace ve el resumen y los gastos del {{ $summary->trip->kind->noun() }}, sin poder cambiar nada.</p>
                <div class="trip-link" x-data="{ copied: false }">
                    <input type="text" readonly value="{{ $url }}" aria-label="Enlace del {{ $summary->trip->kind->noun() }}" x-ref="url" x-on:focus="$el.select()">
                    <button type="button"
                        x-on:click="navigator.clipboard.writeText($refs.url.value).then(() => { copied = true; setTimeout(() => copied = false, 2000) })"
                        x-text="copied ? 'Copiado' : 'Copiar'">Copiar</button>
                </div>
            @else
                <p class="trip-muted">Apagado. Actívalo para enviarles a los demás el resumen del {{ $summary->trip->kind->noun() }}; no necesitan cuenta.</p>
            @endif
            <div class="trip-link-actions">
                {{ $this->shareAction }}
                @if ($summary->trip->share_token)
                    {{ $this->stopSharingAction }}
                @endif
            </div>
        </section>
    </div>
</x-filament-panels::page>
