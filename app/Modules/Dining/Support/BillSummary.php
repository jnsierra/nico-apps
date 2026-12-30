<?php

namespace App\Modules\Dining\Support;

use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Diner;
use App\Modules\Dining\Models\Payment;
use App\Support\Money;
use App\Support\PayerLinks;

/** What the split page of a bill shows, already formatted. */
final class BillSummary
{
    /**
     * @param  list<array{label: string, value: string, tone: ?string}>  $totals
     * @param  list<array{id: int, name: string, pays: bool, due: string, detail: list<string>, link: ?string, moved: list<string>, balance_cents: int, balance: string}>  $rows
     * @param  list<array{id: int, text: string, amount: ?string, active: bool}>  $covers
     * @param  list<array{id: int, text: string, active: bool}>  $links  who puts up the money for whom; id = who is paid for
     * @param  list<array{id: int, text: string, about: string, amount: string, crossed: bool, receipt: ?string}>  $payments  crossed: written by a crossing, and only undone there
     * @param  list<array{from_id: int, to_id: int, from: string, to: string, cents: int, amount: string}>  $transfers  to_id 0 = the restaurant
     * @param  list<array{description: string, owners: string, amount: string, orphan: bool}>  $items  the invoice, on an itemized bill
     * @param  list<string>  $warnings
     * @param  int  $left  cents the restaurant is still owed
     */
    private function __construct(
        public readonly Bill $bill,
        public readonly array $totals,
        public readonly array $rows,
        public readonly array $covers,
        public readonly array $links,
        public readonly array $payments,
        public readonly array $transfers,
        public readonly array $items,
        public readonly array $warnings,
        public readonly bool $ready,
        public readonly int $left,
        public readonly string $text,
    ) {}

    public static function for(Bill $bill): self
    {
        $bill->load(['diners', 'covers', 'payments', 'items.diners']);
        $itemized = $bill->isItemized();
        $split = $bill->split();
        $accounts = $bill->accounts($split);
        $names = $bill->diners->pluck('name', 'id')->all() + [BillAccounts::RESTAURANT => 'el restaurante'];
        $money = fn (int $cents): string => Money::format($cents);
        $percent = fn (int $hundredths): string => Money::formatWeight($hundredths).' %';
        $hasPayments = $bill->payments->isNotEmpty();
        $payerLinks = $bill->payerLinks();
        $due = array_map(fn (array $row): int => $row['due'], $accounts->rows);

        $rows = $bill->diners->map(function (Diner $diner) use ($split, $accounts, $names, $money, $percent, $itemized, $payerLinks, $due): array {
            $row = $split->rows[$diner->id];
            $account = $accounts->rows[$diner->id];
            $detail = [];

            // Where their own part comes from.
            if ($itemized) {
                if ($row['items'] > 0) {
                    $detail[] = 'Sus ítems · '.$money($row['items']);
                }
                if ($row['common'] > 0) {
                    $detail[] = 'Su parte de lo común · '.$money($row['common']);
                }
                if ($row['own'] === 0) {
                    $detail[] = $diner->pays ? 'Sin ítems todavía' : 'No paga y no tiene ítems.';
                }
            } elseif ($row['fixed']) {
                $detail[] = 'Valor fijo · '.$money($row['own']);
            } elseif ($row['seats'] > 0) {
                $seats = Money::formatWeight($row['seats']);
                $detail[] = ($seats === '1' ? '1 cupo' : "{$seats} cupos").' · '.$money($row['own']);
            } elseif ($diner->pays) {
                $detail[] = 'Sin cupo propio';
            } else {
                $detail[] = 'No paga: la cuenta se divide entre los demás.';
            }

            if ($diner->pays) {
                foreach ($row['gives'] as $line) {
                    $detail[] = $line['percent'] === null
                        ? '+ su parte de la cuenta de '.$names[$line['diner']].', que no paga · '.$money($line['cents'])
                        : '+ '.$percent($line['percent']).' de la cuenta de '.$names[$line['diner']].' · '.$money($line['cents']);
                }
                foreach ($row['gets'] as $line) {
                    $detail[] = '− '.$names[$line['payer']].' le cubre el '.$percent($line['percent']).' · '.$money($line['cents']);
                }
            } elseif ($row['own'] > 0) {
                // Who pays for somebody who does not: the chosen ones, and everybody for the rest.
                $who = array_map(fn (array $line): string => $line['payer'] === BillSplit::EVERYBODY
                    ? ($row['gets'] === [$line] ? 'todos los que pagan' : 'el resto, todos los que pagan')
                    : $names[$line['payer']].' ('.$percent($line['percent']).')', $row['gets']);
                $detail[] = $who === []
                    ? 'No paga, y nadie paga por su cuenta todavía.'
                    : 'No paga. Su cuenta la pagan: '.implode(', ', $who).'.';
            }

            $moved = array_values(array_filter([
                $account['paid'] ? 'Pagó al restaurante '.$money($account['paid']) : null,
                $account['given'] ? 'Les dio a otros '.$money($account['given']) : null,
                $account['received'] ? 'Recibió de otros '.$money($account['received']) : null,
            ]));

            return [
                'id' => $diner->id, 'name' => $diner->name, 'pays' => $diner->pays,
                'due' => $money($row['due']), 'detail' => $detail, 'moved' => $moved,
                'link' => PayerLinks::note($diner->id, $payerLinks, $due, $names, $money),
                'balance_cents' => $account['balance'],
                'balance' => match (true) {
                    $account['balance'] < 0 => 'Debe '.$money(-$account['balance']),
                    $account['balance'] > 0 => 'Le deben '.$money($account['balance']),
                    default => 'A paz y salvo',
                },
            ];
        })->all();

        $applied = [];
        foreach ($split->rows as $dinerId => $row) {
            foreach ($row['gets'] as $line) {
                $applied[$line['payer'].'-'.$dinerId] = $line['cents'];
            }
        }

        $covers = $bill->covers->map(fn ($cover): array => [
            'id' => $cover->id,
            'text' => $names[$cover->payer_id].' paga el '.$percent(Money::scale($cover->percent, 2)).' de la cuenta de '.$names[$cover->diner_id],
            'amount' => isset($applied[$cover->payer_id.'-'.$cover->diner_id]) ? $money($applied[$cover->payer_id.'-'.$cover->diner_id]) : null,
            'active' => isset($applied[$cover->payer_id.'-'.$cover->diner_id]),
        ])->all();

        $links = $bill->diners->whereNotNull('paid_by_id')->map(fn (Diner $diner): array => [
            'id' => $diner->id,
            'text' => $names[$diner->paid_by_id].' paga por '.$diner->name,
            'active' => isset($payerLinks[$diner->id]),
        ])->values()->all();

        $payments = $bill->payments->map(fn (Payment $payment): array => [
            'id' => $payment->id,
            'text' => $names[$payment->diner_id].($payment->to_diner_id ? ' le dio a '.$names[$payment->to_diner_id] : ' pagó al restaurante'),
            'about' => $payment->paid_on->translatedFormat('j M Y').($payment->note ? ' · '.$payment->note : ''),
            'amount' => $money(Money::toCents($payment->amount)),
            'crossed' => (bool) $payment->crossing_id,
            'receipt' => $payment->receipt,
        ])->all();

        $transfers = array_map(fn (array $line): array => [
            'from_id' => $line['from'], 'to_id' => $line['to'], 'from' => $names[$line['from']], 'to' => $names[$line['to']],
            'cents' => $line['cents'], 'amount' => $money($line['cents']),
        ], $accounts->transfers);

        $tip = Money::toCents($bill->tip);
        $totals = [['label' => 'Total a repartir', 'value' => $money($split->total), 'tone' => null]];
        if ($tip > 0) {
            $totals[] = ['label' => 'De eso, propina', 'value' => $money($tip), 'tone' => null];
        }
        if (! $itemized) {
            $totals[] = ['label' => 'Valor de un cupo', 'value' => $split->perSeat() === null ? '—' : $money($split->perSeat()), 'tone' => null];
        }
        $totals[] = ['label' => 'Repartido', 'value' => $money($split->assigned()).' de '.$money($split->total), 'tone' => $split->unassigned === 0 ? 'plus' : 'minus'];
        $totals[] = ['label' => 'Pagado al restaurante', 'value' => $money($accounts->paid), 'tone' => null];
        $restaurantLeft = $split->total - $accounts->paid;
        $totals[] = $restaurantLeft < 0
            ? ['label' => 'Pagado de más al restaurante', 'value' => $money(-$restaurantLeft), 'tone' => 'minus']
            : ['label' => 'Falta pagarle al restaurante', 'value' => $money($restaurantLeft), 'tone' => $restaurantLeft === 0 ? 'plus' : null];

        $hasPayers = $bill->diners->contains('pays', true);
        $ready = $hasPayers;
        $orphans = $itemized ? $bill->items->filter(fn ($item): bool => ! $item->is_common && $item->diners->isEmpty())->count() : 0;
        $registered = $itemized ? Money::toCents($bill->tip) + $bill->items->sum(fn ($item): int => Money::toCents($item->amount)) : 0;

        // A bill that does not add up is said, not refused: which way it is off, and the likely reason.
        $mismatch = match (true) {
            ! $hasPayers || $split->unassigned === 0 => null,
            $itemized && $registered < $split->total => 'La cuenta no cuadra: faltan '.$money($split->total - $registered).' por registrar. Los ítems suman '
                .$money($registered - Money::toCents($bill->tip)).' y la factura dice '.$money(Money::toCents($bill->amount)).'.',
            $itemized && $registered > $split->total => 'La cuenta no cuadra: sobran '.$money($registered - $split->total).'. Los ítems suman '
                .$money($registered - Money::toCents($bill->tip)).' y la factura dice '.$money(Money::toCents($bill->amount)).'.',
            $itemized => 'La cuenta no cuadra: faltan '.$money($split->unassigned).' por repartir.'
                .($orphans ? ' Hay '.($orphans === 1 ? '1 ítem sin dueño' : "{$orphans} ítems sin dueño").'.' : ''),
            $split->unassigned > 0 => 'La cuenta no cuadra: faltan '.$money($split->unassigned).' por repartir. Los valores fijos suman menos que la cuenta y nadie paga por cupos.',
            default => 'La cuenta no cuadra: sobran '.$money(-$split->unassigned).'. Los valores fijos suman más que la cuenta.',
        };

        $warnings = array_values(array_filter([
            $bill->diners->isEmpty() ? 'Agrega los comensales en «Datos de la cuenta».' : null,
            $bill->diners->isNotEmpty() && ! $hasPayers ? 'Nadie paga todavía: marca al menos un comensal con «Paga».' : null,
            $itemized && $bill->items->isEmpty() && $hasPayers ? 'Todavía no hay ítems: regístralos en «Datos de la cuenta».' : null,
            $itemized && $bill->items->isEmpty() ? null : $mismatch,
            $restaurantLeft < 0 ? 'Los pagos al restaurante suman '.$money(-$restaurantLeft).' más que la cuenta. Revisa los pagos, o sube el valor o la propina si de verdad se pagó eso.' : null,
        ]));

        $items = $itemized ? $bill->items->map(fn ($item): array => [
            'description' => $item->description,
            'owners' => match (true) {
                $item->is_common => 'Común: entre los que pagan',
                $item->diners->isEmpty() => 'Sin dueño',
                default => $item->diners->sortBy('sort_order')->pluck('name')->join(', '),
            },
            'amount' => $money(Money::toCents($item->amount)),
            'orphan' => ! $item->is_common && $item->diners->isEmpty(),
        ])->all() : [];
        if ($itemized && $tip > 0) {
            $items[] = ['description' => 'Propina', 'owners' => 'Común: entre los que pagan', 'amount' => $money($tip), 'orphan' => false];
        }

        $lines = [$bill->name.' · '.$bill->eaten_on->translatedFormat('j M Y'), 'Total: '.$money($split->total).($tip > 0 ? ' (con propina)' : '')];
        foreach ($rows as $row) {
            $account = $accounts->rows[$row['id']];
            if ($account['due'] === 0 && $account['balance'] === 0 && ! $account['paid'] && ! $account['given'] && ! $account['received']) {
                continue;
            }
            // Before any money is on record the text is just the split; after, it is the accounts.
            $lines[] = $row['name'].': '.($hasPayments
                ? 'le toca '.$row['due']
                    .($account['paid'] ? ', pagó al restaurante '.$money($account['paid']) : '')
                    .($account['given'] ? ', les dio a otros '.$money($account['given']) : '')
                    .($account['received'] ? ', recibió de otros '.$money($account['received']) : '')
                    .' → '.mb_strtolower(mb_substr($row['balance'], 0, 1)).mb_substr($row['balance'], 1)
                : $row['due'])
                .($row['link'] ? ' ('.mb_strtolower(mb_substr($row['link'], 0, 1)).mb_substr($row['link'], 1).')' : '');
        }
        if ($hasPayments && $transfers) {
            $lines[] = '';
            $lines[] = 'Para quedar a paz y salvo:';
            foreach ($transfers as $line) {
                $lines[] = $line['from'].' → '.$line['to'].': '.$line['amount'];
            }
        } elseif ($hasPayments && $ready && $restaurantLeft === 0) {
            $lines[] = '';
            $lines[] = 'Todos a paz y salvo.';
        }
        if ($mismatch) {
            $lines[] = '';
            $lines[] = 'Ojo: '.mb_strtolower(mb_substr($mismatch, 0, 1)).mb_substr($mismatch, 1);
        }

        // Money::format joins symbol and number with a non-breaking space; a plain space pastes better everywhere.
        return new self($bill, $totals, $rows, $covers, $links, $payments, $transfers, $items, $warnings, $ready, max(0, $restaurantLeft), str_replace("\u{a0}", ' ', implode("\n", $lines)));
    }
}
