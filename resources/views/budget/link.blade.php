@php
    $formErrors = $errors->getBag('expense');
    $retry = $formErrors->any();
    $month = fn (int $shift): string => route('budget.link', [$person->access_token, 'mes' => \App\Modules\Budget\Support\Period::shift($period, $shift)]);
    $ticked = array_map('intval', (array) old('members', []));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Presupuesto · {{ $summary->label }}</title>
    <link rel="stylesheet" href="{{ asset('trips.css') }}?v={{ \App\Providers\Filament\AppPanelProvider::TRIPS_CSS_VERSION }}">
</head>
<body class="trip-public">
    <main class="trip-summary">
        <header class="trip-header">
            <h1>Presupuesto del hogar</h1>
            <p class="trip-muted">Presupuesto contra lo gastado en el mes</p>
        </header>

        {{-- Whose link this is, before anything else: what is sent from here goes in their name. --}}
        <p class="trip-whose">
            <span>Este es el enlace de</span>
            <strong>{{ $person->name }}</strong>
        </p>

        @if (session('status'))
            <p class="trip-flash" role="status">{{ session('status') }}</p>
        @endif

        <section class="trip-card" id="gasto">
            <h2>Registrar un gasto</h2>
            @if (! $canSend)
                <p class="trip-empty">Tienes muchos envíos por aprobar. Espera a que los revisen antes de enviar más.</p>
            @elseif (! $categories)
                <p class="trip-empty">Todavía no hay categorías en el presupuesto.</p>
            @else
                <p class="trip-muted">¿Gastaste algo? Regístralo aquí. Entra al mes cuando lo aprueben.</p>
                <details class="trip-disclose trip-disclose-wide" @if ($retry) open @endif>
                    <summary>Nuevo gasto</summary>
                    @if ($retry)
                        <ul class="trip-errors" role="alert">
                            @foreach ($formErrors->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    @endif
                    <form method="post" action="{{ route('budget.link.expense', $person->access_token) }}" class="trip-form">
                        <input type="hidden" name="nonce" value="{{ \Illuminate\Support\Str::random(24) }}">
                        <label class="trip-field">
                            <span>Qué fue</span>
                            <input type="text" name="description" required maxlength="200" value="{{ $retry ? old('description') : '' }}" placeholder="Mercado, almuerzo, gasolina…">
                        </label>
                        <div class="trip-fields">
                            <label class="trip-field">
                                <span>Valor</span>
                                <input type="text" name="amount" inputmode="decimal" autocomplete="off" required maxlength="30" value="{{ $retry ? old('amount') : '' }}" placeholder="120.000">
                            </label>
                            <label class="trip-field">
                                <span>Fecha</span>
                                <input type="date" name="spent_on" required value="{{ $retry ? old('spent_on') : now()->toDateString() }}">
                            </label>
                        </div>
                        <label class="trip-field">
                            <span>Categoría</span>
                            <select name="category" required>
                                <option value="" disabled @selected(! $retry || ! old('category'))>Elige una</option>
                                @foreach ($categories as $id => $name)
                                    <option value="{{ $id }}" @selected($retry && (int) old('category') === $id)>{{ $name }}</option>
                                @endforeach
                            </select>
                        </label>
                        @if ($members)
                            <fieldset class="trip-field trip-checks">
                                <legend>Quiénes estaban (opcional)</legend>
                                <div>
                                    @foreach ($members as $id => $name)
                                        <label>
                                            <input type="checkbox" name="members[]" value="{{ $id }}" @checked($retry && in_array($id, $ticked, true))>
                                            <span>{{ $name }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </fieldset>
                        @endif
                        <label class="trip-field">
                            <span>Nota (opcional)</span>
                            <input type="text" name="notes" maxlength="500" value="{{ $retry ? old('notes') : '' }}">
                        </label>
                        <button type="submit" class="trip-button">Enviar gasto</button>
                    </form>
                </details>
            @endif
        </section>

        @if ($sent)
            <section class="trip-card" id="enviados">
                <h2>Lo que enviaste</h2>
                <ul class="trip-rows">
                    @foreach ($sent as $item)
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
                                    <form method="post" action="{{ route('budget.link.withdraw', [$person->access_token, $item['id']]) }}">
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

        <nav class="trip-months" aria-label="Mes">
            <a href="{{ $month(-1) }}">‹ {{ \App\Modules\Budget\Support\Period::label(\App\Modules\Budget\Support\Period::shift($period, -1)) }}</a>
            <strong>{{ $summary->label }}</strong>
            <a href="{{ $month(1) }}">{{ \App\Modules\Budget\Support\Period::label(\App\Modules\Budget\Support\Period::shift($period, 1)) }} ›</a>
        </nav>

        @if ($summary->empty)
            <p class="trip-notice"><span>Todavía no hay presupuesto ni gastos en {{ $summary->label }}.</span></p>
        @endif

        @include('budget._summary', ['summary' => $summary])

        <section class="trip-card" id="gastos">
            <h2>Gastos de {{ $summary->label }}</h2>
            @if ($expenses)
                <ul class="trip-rows">
                    @foreach ($expenses as $expense)
                        <li class="trip-row">
                            <div class="trip-row-main trip-row-stack">
                                <strong>{{ $expense['description'] }}</strong>
                                <span class="trip-muted">{{ $expense['date'] }} · {{ $expense['about'] }}</span>
                            </div>
                            <div class="trip-row-side"><span class="trip-amount">{{ $expense['amount'] }}</span></div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="trip-empty">Sin gastos en este mes.</p>
            @endif
        </section>

        <footer class="trip-muted trip-footer">Actualizado {{ now()->translatedFormat('j M Y, g:i a') }}</footer>
    </main>
</body>
</html>
