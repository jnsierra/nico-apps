{{--
    "Registrar un pago" under a line somebody has to pay, on their link. Sends a notice; no account changes.
    $action, $currency, $amount (as parseLocal reads it); $line: [name, value] of the hidden field that says
    which line; $retry: whether this is the form that came back with errors.
--}}
<details class="trip-disclose trip-disclose-wide" @if ($retry) open @endif>
    <summary>Registrar un pago</summary>
    <form method="post" action="{{ $action }}" enctype="multipart/form-data" class="trip-form">
        <input type="hidden" name="nonce" value="{{ \Illuminate\Support\Str::random(24) }}">
        <input type="hidden" name="{{ $line[0] }}" value="{{ $line[1] }}">
        <div class="trip-fields">
            <label class="trip-field">
                <span>Cuánto le pagaste ({{ $currency }})</span>
                <input type="text" name="amount" inputmode="decimal" autocomplete="off" required maxlength="30" value="{{ $retry ? old('amount') : $amount }}">
            </label>
            <label class="trip-field">
                <span>Fecha</span>
                <input type="date" name="happened_on" required value="{{ $retry ? old('happened_on') : now()->toDateString() }}">
            </label>
        </div>
        <label class="trip-field">
            <span>Comprobante (opcional: imagen o PDF, máximo 10 MB)</span>
            <input type="file" name="receipt" accept="image/jpeg,image/png,image/webp,application/pdf">
        </label>
        <label class="trip-field">
            <span>Nota (opcional)</span>
            <input type="text" name="notes" maxlength="255" value="{{ $retry ? old('notes') : '' }}" placeholder="Transferencia, efectivo…">
        </label>
        <button type="submit" class="trip-button">Enviar pago</button>
        <p class="trip-muted">Las cuentas cambian cuando lo aprueben. El comprobante lo ven quien lleva las cuentas y la persona a quien le pagaste.</p>
    </form>
</details>
