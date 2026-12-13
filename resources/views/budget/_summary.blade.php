{{--
    One month against the budget: the panel's month page and a person's own link show the same.
    $itemAction (panel only): a closure giving the "Registrar" button of a budget line.
    $expensesUrl (panel only): where the month's expenses are listed.
--}}
    <dl class="trip-totals trip-totals-3">
        @foreach ($summary->totals as $total)
            <div class="trip-total">
                <dt>{{ $total['label'] }}</dt>
                <dd @class(['trip-plus' => $total['tone'] === 'plus', 'trip-minus' => $total['tone'] === 'minus'])>{{ $total['value'] }}</dd>
            </div>
        @endforeach
    </dl>

    <section class="trip-card">
        <h2>Presupuesto y gasto por categoría</h2>
        @if ($summary->categories)
            <ul class="trip-rows">
                @foreach ($summary->categories as $category)
                    <li class="trip-row">
                        <div class="trip-row-main trip-row-stack">
                            <strong>{{ $category['name'] }}</strong>
                            <span @class(['trip-bar', 'trip-bar-over' => $category['over']]) aria-hidden="true"><span style="width: {{ $category['bar'] }}%"></span></span>
                            <span class="trip-muted">{{ $category['spent'] }} de {{ $category['budget'] }} · {{ $category['percent'] }} %</span>
                        </div>
                        <div class="trip-row-side">
                            <span @class(['trip-amount', 'trip-minus' => $category['over']])>{{ $category['left'] }}</span>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($summary->unlinked)
                <p class="trip-muted trip-card-foot">De lo gastado, {{ $summary->unlinked }} no apunta a ningún ítem del presupuesto.</p>
            @endif
        @else
            <p class="trip-empty">Nada que mostrar todavía.</p>
        @endif
        @isset($expensesUrl)
            <div class="trip-link-actions trip-card-foot">
                <a class="trip-text-link" href="{{ $expensesUrl }}">Ver los {{ $summary->expenseCount }} gastos de {{ $summary->label }}</a>
            </div>
        @endisset
    </section>

    @if ($summary->items)
        <section class="trip-card">
            <h2>Ítems del presupuesto</h2>
            <p class="trip-muted">
                {{ $summary->pendingItems === 0 ? 'Todos tienen al menos un gasto este mes.' : ($summary->pendingItems === 1 ? 'Falta 1 por pagar este mes.' : "Faltan {$summary->pendingItems} por pagar este mes.") }}
                Un ítem queda pagado cuando un gasto del mes apunta a él.
            </p>
            <ul class="trip-rows">
                @foreach ($summary->items as $item)
                    <li class="trip-row">
                        <div class="trip-row-main trip-row-stack">
                            <span>
                                <strong>{{ $item['description'] }}</strong>
                                <span @class(['trip-tag', 'trip-tag-wait' => ! $item['paid']])>{{ $item['status'] }}</span>
                            </span>
                            <span class="trip-muted">{{ $item['about'] }}@if ($item['spent']) · gastado {{ $item['spent'] }}@endif</span>
                        </div>
                        <div class="trip-row-side">
                            <span class="trip-amount">{{ $item['budget'] }}</span>
                            @isset($itemAction)
                            <span class="trip-row-actions">{{ $itemAction($item['id']) }}</span>
                        @endisset
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($summary->people)
        <section class="trip-card">
            <h2>Balance por persona</h2>
            <p class="trip-muted">Lo que no es de nadie en particular se divide por partes iguales.</p>
            <ul class="trip-rows">
                @foreach ($summary->people as $person)
                    <li class="trip-row">
                        <div class="trip-row-main trip-row-stack">
                            <strong>{{ $person['name'] }}</strong>
                            <dl class="trip-facts">
                                @foreach ($person['facts'] as $fact)
                                    <div>
                                        <dt>{{ $fact['label'] }}</dt>
                                        <dd>{{ $fact['value'] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                        <div class="trip-row-side trip-row-stack">
                            <span class="trip-muted">Le queda según el presupuesto</span>
                            <span @class(['trip-amount', 'trip-minus' => $person['planned_cents'] < 0])>{{ $person['planned'] }}</span>
                            <span class="trip-muted">Le queda según lo gastado</span>
                            <span @class(['trip-amount', 'trip-minus' => $person['real_cents'] < 0, 'trip-plus' => $person['real_cents'] >= 0])>{{ $person['real'] }}</span>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($summary->members)
        <section class="trip-card">
            <h2>Por familiar</h2>
            <p class="trip-muted">Cada gasto se divide en partes iguales entre quienes estaban.</p>
            <ul class="trip-rows">
                @foreach ($summary->members as $member)
                    <li class="trip-row">
                        <div class="trip-row-main">
                            <strong>{{ $member['name'] }}</strong>
                            <span class="trip-muted">{{ $member['count'] }}</span>
                        </div>
                        <div class="trip-row-side">
                            <span class="trip-amount">{{ $member['amount'] }}</span>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($summary->untagged)
                <p class="trip-muted trip-card-foot">{{ $summary->untagged }} de lo gastado no tiene a nadie marcado.</p>
            @endif
        </section>
    @endif

@foreach (['Por dueño' => $summary->owners, 'Por tipo de gasto' => $summary->kinds] as $title => $groups)
        @if ($groups)
            <section class="trip-card">
                <h2>{{ $title }}</h2>
                <ul class="trip-rows">
                    @foreach ($groups as $group)
                        <li class="trip-row">
                            <div class="trip-row-main">
                                <strong>{{ $group['name'] }}</strong>
                                <span class="trip-muted">{{ $group['items'] === 1 ? '1 ítem' : "{$group['items']} ítems" }}</span>
                            </div>
                            <div class="trip-row-side">
                                <span class="trip-muted">gastado {{ $group['spent'] }} de</span>
                                <span class="trip-amount">{{ $group['budget'] }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endforeach
