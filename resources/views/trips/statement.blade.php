@php
    $me = $statement->participant;
    $trip = $statement->trip;
    $expenseErrors = $errors->getBag('expense');
    $paymentErrors = $errors->getBag('payment');
    $nonce = fn (): string => \Illuminate\Support\Str::random(24);
    $today = now()->toDateString();
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $me->name }} · {{ $trip->name }}</title>
    <link rel="stylesheet" href="{{ asset('trips.css') }}?v={{ \App\Providers\Filament\AppPanelProvider::TRIPS_CSS_VERSION }}">
</head>
<body class="trip-public">
    <main class="trip-summary">
        <header class="trip-header">
            <h1>{{ $trip->name }}</h1>
            @if ($dates = \App\Modules\Trips\Filament\Resources\Trips\TripResource::dates($trip))
                <p class="trip-muted">{{ $dates }}</p>
            @endif
        </header>

        {{-- Whose page this is, before anything else: the link is personal and it must be obvious. --}}
        <p class="trip-whose">
            <span>Esta es la cuenta de</span>
            <strong>{{ $me->name }}</strong>
        </p>

        @if (session('status'))
            <p class="trip-flash" role="status">{{ session('status') }}</p>
        @endif

        <section class="trip-card trip-account">
            <h2>{{ $me->name }}, así va tu cuenta</h2>
            @if ($statement->account['cents'] < 0)
                <p class="trip-balance trip-minus">Debes {{ $statement->account['amount'] }}</p>
            @elseif ($statement->account['cents'] > 0)
                <p class="trip-balance trip-plus">Te deben {{ $statement->account['amount'] }}</p>
            @else
                <p class="trip-balance">Estás a paz y salvo</p>
            @endif
            @if ($statement->account['link'])
                <p class="trip-moved">{{ $statement->account['link'] }}</p>
            @endif
            <dl class="trip-facts">
                <div><dt>Pagaste en gastos</dt><dd>{{ $statement->account['paid'] }}</dd></div>
                <div><dt>Te corresponde</dt><dd>{{ $statement->account['share'] }}</dd></div>
                @if ($statement->summary->hasPayments)
                    <div><dt>Pagos que hiciste</dt><dd>{{ $statement->account['sent'] }}</dd></div>
                    <div><dt>Pagos que recibiste</dt><dd>{{ $statement->account['received'] }}</dd></div>
                @endif
            </dl>
        </section>

        <section class="trip-card" id="pagos">
            <h2>Lo que te toca</h2>
            @if ($crossing)
                <p class="trip-notice"><span>Este {{ $trip->kind->noun() }} se está cruzando con otros. No pagues estas líneas: paga lo que dice {{ $general ? '«Tu cuenta general»' : 'quien lleva las cuentas' }}. Quedan en ceros cuando todos hayan pagado.</span></p>
            @endif
            @if ($paymentErrors->any())
                <ul class="trip-errors" role="alert">
                    @foreach ($paymentErrors->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($statement->lines)
                <ul class="trip-rows">
                    @foreach ($statement->lines as $line)
                        <li class="trip-row">
                            <div class="trip-row-main">
                                @if ($line['out'])
                                    <span>Le pagas a</span> <strong>{{ $line['other'] }}</strong>
                                @else
                                    <strong>{{ $line['other'] }}</strong> <span>te paga</span>
                                @endif
                                @if ($line['notice'])
                                    <span class="trip-tag trip-tag-wait">Aviso enviado · por aprobar</span>
                                @endif
                            </div>
                            <div class="trip-row-side">
                                <span class="trip-amount">{{ $line['amount'] }}</span>
                            </div>
                            @if ($line['out'] && ! $line['notice'] && $statement->canSend && ! $crossing)
                                @php($retry = $paymentErrors->any() && (int) old('to') === $line['other_id'])
                                <details class="trip-disclose" @if ($retry) open @endif>
                                    <summary>Ya pagué</summary>
                                    <form method="post" action="{{ route('trips.statement.payment', $me->access_token) }}" class="trip-form">
                                        <input type="hidden" name="nonce" value="{{ $nonce() }}">
                                        <input type="hidden" name="to" value="{{ $line['other_id'] }}">
                                        <div class="trip-fields">
                                            <label class="trip-field">
                                                <span>Cuánto le pagaste ({{ $trip->base_currency }})</span>
                                                <input type="text" name="amount" inputmode="decimal" autocomplete="off" required maxlength="30"
                                                    value="{{ $retry ? old('amount') : $line['plain'] }}">
                                            </label>
                                            <label class="trip-field">
                                                <span>Fecha</span>
                                                <input type="date" name="happened_on" required value="{{ $retry ? old('happened_on') : $today }}">
                                            </label>
                                        </div>
                                        <label class="trip-field">
                                            <span>Nota (opcional)</span>
                                            <input type="text" name="notes" maxlength="500" value="{{ $retry ? old('notes') : '' }}" placeholder="Transferencia, efectivo…">
                                        </label>
                                        <button type="submit" class="trip-button">Avisar el pago</button>
                                        <p class="trip-muted">Baja de tu saldo cuando lo aprueben.</p>
                                    </form>
                                </details>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="trip-empty">No tienes pagos pendientes con nadie.</p>
            @endif
        </section>

        @if ($general)
            @include('accounts._general', ['general' => $general, 'current' => 'trip:'.$trip->id])
        @endif

        <section class="trip-card" id="corte">
            <h2>Tu cuenta por fecha</h2>
            <p class="trip-muted">Mira si estabas al día en una fecha. Cuentan los gastos y pagos con fecha hasta ese día.</p>
            <form method="get" action="{{ route('trips.statement', $me->access_token) }}#corte" class="trip-as-of">
                <label class="trip-field">
                    <span>Fecha</span>
                    <input type="date" name="corte" required min="2000-01-01" max="2099-12-31" value="{{ $asOf->date->toDateString() }}">
                </label>
                <button type="submit" class="trip-button">Ver</button>
            </form>
            @php($then = $asOf->people[$me->id])
            @if ($asOf->empty)
                <p class="trip-empty">No había gastos ni pagos registrados hasta el {{ $asOf->day }}.</p>
            @else
                <p class="trip-verdict">
                    @if ($then['cents'] < 0)
                        <span class="trip-minus">Al {{ $asOf->day }} debías {{ $then['amount'] }}</span>
                    @elseif ($then['cents'] > 0)
                        <span class="trip-plus">Al {{ $asOf->day }} te debían {{ $then['amount'] }}</span>
                    @else
                        <span class="trip-plus">Al {{ $asOf->day }} estabas al día</span>
                    @endif
                </p>
                @if ($mine = $asOf->transfersOf($me->id))
                    <ul class="trip-rows">
                        @foreach ($mine as $transfer)
                            <li class="trip-row">
                                <div class="trip-row-main">
                                    @if ($transfer['from_id'] === $me->id)
                                        <span>Le debías a</span> <strong>{{ $transfer['to'] }}</strong>
                                    @else
                                        <strong>{{ $transfer['from'] }}</strong> <span>te debía</span>
                                    @endif
                                </div>
                                <div class="trip-row-side"><span class="trip-amount">{{ $transfer['amount'] }}</span></div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endif
        </section>

        <section class="trip-card" id="gasto">
            <h2>Registrar un gasto</h2>
            @if (! $statement->canSend)
                <p class="trip-empty">Tienes muchos envíos por aprobar. Espera a que los revisen antes de enviar más.</p>
            @else
                <p class="trip-muted">¿Pagaste algo del {{ $trip->kind->noun() }}? Regístralo aquí. Entra a las cuentas cuando lo aprueben.</p>
                <details class="trip-disclose trip-disclose-wide" @if ($expenseErrors->any()) open @endif>
                    <summary>Nuevo gasto</summary>
                    @if ($expenseErrors->any())
                        <ul class="trip-errors" role="alert">
                            @foreach ($expenseErrors->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @php($retry = $expenseErrors->any())
                    <form method="post" action="{{ route('trips.statement.expense', $me->access_token) }}" class="trip-form">
                        <input type="hidden" name="nonce" value="{{ $nonce() }}">
                        <label class="trip-field">
                            <span>Qué fue</span>
                            <input type="text" name="description" required maxlength="120" value="{{ $retry ? old('description') : '' }}" placeholder="{{ $trip->kind === \App\Modules\Trips\Enums\TripKind::Event ? 'Cena, bebidas, mercado…' : 'Almuerzo, peajes, mercado…' }}">
                        </label>
                        <div class="trip-fields">
                            <label class="trip-field">
                                <span>Valor ({{ $trip->base_currency }})</span>
                                <input type="text" name="amount" inputmode="decimal" autocomplete="off" required maxlength="30" value="{{ $retry ? old('amount') : '' }}" placeholder="120.000">
                            </label>
                            <label class="trip-field">
                                <span>Fecha</span>
                                <input type="date" name="happened_on" required value="{{ $retry ? old('happened_on') : $today }}">
                            </label>
                        </div>
                        <div class="trip-fields">
                            <label class="trip-field">
                                <span>Categoría</span>
                                <select name="category" required>
                                    @foreach ($trip->categoryOptions() as $category => $label)
                                        <option value="{{ $category }}" @selected(($retry ? old('category') : 'food') === $category)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="trip-field">
                                <span>Quién pagó</span>
                                <select name="paid_by" required>
                                    @foreach ($statement->payers as $id => $name)
                                        <option value="{{ $id }}" @selected((int) ($retry ? old('paid_by') : $me->id) === $id)>{{ $id === $me->id ? $name.' (yo)' : $name }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        <details class="trip-disclose" @if ($retry && array_filter((array) old('payers'))) open @endif>
                            <summary>¿Pagaron entre varios?</summary>
                            <fieldset class="trip-field trip-weights trip-payers">
                                <legend>Cuánto puso cada uno ({{ $trip->base_currency }})</legend>
                                <p class="trip-muted">Debe sumar el valor del gasto. Si llenas esto, no cuenta lo que diga «Quién pagó». Vacío = no puso nada.</p>
                                @foreach ($statement->payers as $id => $name)
                                    <label>
                                        <span>{{ $id === $me->id ? $name.' (yo)' : $name }}</span>
                                        <input type="text" name="payers[{{ $id }}]" inputmode="decimal" autocomplete="off" maxlength="30"
                                            value="{{ $retry ? old('payers.'.$id) : '' }}" aria-label="Cuánto puso {{ $name }}">
                                    </label>
                                @endforeach
                            </fieldset>
                        </details>
                        <fieldset class="trip-field trip-weights">
                            <legend>Entre quiénes se reparte</legend>
                            <p class="trip-muted">Personas por las que paga cada uno en este gasto. Cámbialo si alguien cubre la parte de otro (por ejemplo 1,5). 0 o vacío = no participa.</p>
                            @foreach ($statement->people as $id => $person)
                                <label>
                                    <span>{{ $person['name'] }}</span>
                                    <input type="text" name="split[{{ $id }}]" inputmode="decimal" autocomplete="off" maxlength="6"
                                        value="{{ $retry ? old('split.'.$id) : $person['weight'] }}" aria-label="Personas por las que paga {{ $person['name'] }}">
                                </label>
                            @endforeach
                        </fieldset>
                        <label class="trip-field">
                            <span>Nota (opcional)</span>
                            <input type="text" name="notes" maxlength="500" value="{{ $retry ? old('notes') : '' }}">
                        </label>
                        <button type="submit" class="trip-button">Enviar gasto</button>
                    </form>
                </details>
            @endif
        </section>

        @if ($statement->sent)
            <section class="trip-card" id="enviados">
                <h2>Lo que enviaste</h2>
                <ul class="trip-rows">
                    @foreach ($statement->sent as $item)
                        <li class="trip-row">
                            <div class="trip-row-main trip-row-stack">
                                <strong>{{ $item['title'] }}</strong>
                                <span class="trip-muted">{{ $item['detail'] }}</span>
                                @if (! $item['pending'] && $item['review_note'])
                                    <span class="trip-muted">Motivo: {{ $item['review_note'] }}</span>
                                @endif
                            </div>
                            <div class="trip-row-side">
                                <span class="trip-amount">{{ $item['amount'] }}</span>
                                @if ($item['pending'])
                                    <span class="trip-tag trip-tag-wait">Por aprobar</span>
                                    <form method="post" action="{{ route('trips.statement.withdraw', [$me->access_token, $item['id']]) }}">
                                        <button type="submit" class="trip-button trip-button-quiet">Retirar</button>
                                    </form>
                                @else
                                    <span class="trip-tag trip-tag-no">No aprobado</span>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if ($statement->movements)
            <section class="trip-card">
                <h2>Tus movimientos</h2>
                <ul class="trip-rows">
                    @foreach ($statement->movements as $movement)
                        <li class="trip-row">
                            <div class="trip-row-main trip-row-stack">
                                <strong>{{ $movement['title'] }}</strong>
                                <span class="trip-muted">{{ $movement['detail'] }}</span>
                            </div>
                            <div class="trip-row-side"><span class="trip-amount">{{ $movement['amount'] }}</span></div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <h2 class="trip-divider">Resumen del {{ $trip->kind->noun() }}</h2>

        @include('trips._summary', ['summary' => $statement->summary, 'highlight' => $me->id])
        @include('trips._expenses', ['summary' => $statement->summary])

        <footer class="trip-muted trip-footer">Actualizado {{ now()->translatedFormat('j M Y, g:i a') }}</footer>
    </main>
</body>
</html>
