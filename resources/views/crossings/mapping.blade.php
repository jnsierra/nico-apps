<x-filament-panels::page>
    <div class="trip-summary">
        @foreach (['Con saldos pendientes' => $open, 'En ceros' => $settled] as $title => $events)
            @if ($events)
                <h2 class="trip-divider">{{ $title }}</h2>
                @foreach ($events as ['event' => $event, 'people' => $people])
                    <section class="trip-card">
                        <h2><a href="{{ $event->url }}">{{ $event->name }}</a></h2>
                        <p class="trip-muted">{{ $event->about() }}{{ $event->blocked ? ' · '.$event->blocked : '' }}</p>
                        @if ($event->members)
                            <ul class="trip-rows">
                                @foreach ($event->members as $id => $member)
                                    <li class="trip-row">
                                        <div class="trip-row-main">
                                            <strong>{{ $member['name'] }}</strong>
                                            @if (isset($people[$id]))
                                                <span class="trip-arrow" aria-hidden="true">→</span>
                                                <span class="trip-sr">es</span>
                                                <span>{{ $people[$id] }}</span>
                                            @else
                                                <span class="trip-tag trip-tag-wait">Sin mapear</span>
                                            @endif
                                        </div>
                                        <div class="trip-row-side">
                                            @if ($member['cents'])
                                                <span @class(['trip-amount', 'trip-plus' => $member['cents'] > 0, 'trip-minus' => $member['cents'] < 0])>{{ $member['cents'] > 0 ? 'Le deben' : 'Debe' }} {{ \App\Support\Money::format(abs($member['cents']), $event->currency) }}</span>
                                            @else
                                                <span class="trip-muted">A paz y salvo</span>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                            <div class="trip-link-actions trip-card-foot">
                                {{ ($this->mapAction)(['source' => $event->source, 'event' => $event->id]) }}
                            </div>
                        @else
                            <p class="trip-empty">Sin participantes todavía.</p>
                        @endif
                    </section>
                @endforeach
            @endif
        @endforeach
        @if (! $open && ! $settled)
            <p class="trip-empty">Todavía no hay viajes ni cuentas de restaurante.</p>
        @endif
    </div>
</x-filament-panels::page>
