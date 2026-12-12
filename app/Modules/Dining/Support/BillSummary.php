<?php

namespace App\Modules\Dining\Support;

use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Diner;
use App\Support\Money;

/** What the split page of a bill shows, already formatted. */
final class BillSummary
{
    /**
     * @param  list<array{label: string, value: string}>  $totals
     * @param  list<array{id: int, name: string, pays: bool, has_paid: bool, due_cents: int, due: string, detail: list<string>}>  $rows
     * @param  list<array{id: int, text: string, amount: ?string, active: bool}>  $covers
     */
    private function __construct(
        public readonly Bill $bill,
        public readonly array $totals,
        public readonly array $rows,
        public readonly array $covers,
        public readonly ?string $warning,
        public readonly string $text,
    ) {}

    public static function for(Bill $bill): self
    {
        $bill->load(['diners', 'covers']);
        $split = $bill->split();
        $names = $bill->diners->pluck('name', 'id');
        $money = fn (int $cents): string => Money::format($cents);
        $percent = fn (int $hundredths): string => Money::formatWeight($hundredths).' %';

        $rows = $bill->diners->map(function (Diner $diner) use ($split, $names, $money, $percent): array {
            $row = $split->rows[$diner->id];
            $detail = [];

            if (! $diner->pays) {
                $detail[] = 'No paga: su parte se reparte entre los cupos de los demás.';
            } elseif ($row['seats'] > 0) {
                $seats = Money::formatWeight($row['seats']);
                $detail[] = ($seats === '1' ? '1 cupo' : "{$seats} cupos").' · '.$money($row['own']);
            } else {
                $detail[] = 'Sin cupo propio';
            }

            foreach ($row['gives'] as $line) {
                $detail[] = '+ '.$percent($line['percent']).' de la cuenta de '.$names[$line['diner']].' · '.$money($line['cents']);
            }
            foreach ($row['gets'] as $line) {
                $detail[] = '− '.$names[$line['payer']].' le cubre el '.$percent($line['percent']).' · '.$money($line['cents']);
            }

            return [
                'id' => $diner->id, 'name' => $diner->name, 'pays' => $diner->pays, 'has_paid' => $diner->has_paid,
                'due_cents' => $row['due'], 'due' => $money($row['due']), 'detail' => $detail,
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

        $collected = array_sum(array_map(fn (array $row): int => $row['has_paid'] ? $row['due_cents'] : 0, $rows));
        $tip = Money::toCents($bill->tip);

        $totals = [['label' => 'Total a repartir', 'value' => $money($split->total)]];
        if ($tip > 0) {
            $totals[] = ['label' => 'De eso, propina', 'value' => $money($tip)];
        }
        $totals[] = ['label' => 'Valor de un cupo', 'value' => $split->perSeat() === null ? '—' : $money($split->perSeat())];
        $totals[] = ['label' => 'Falta por recoger', 'value' => $money($split->total - $split->unassigned - $collected)];

        $warning = match (true) {
            $bill->diners->isEmpty() => 'Agrega los comensales en «Datos de la cuenta».',
            $split->unassigned > 0 => 'Nadie paga todavía: marca al menos un comensal con «Paga» y un cupo.',
            default => null,
        };

        $lines = [$bill->name.' · '.$bill->eaten_on->translatedFormat('j M Y'), 'Total: '.$money($split->total).($tip > 0 ? ' (con propina)' : '')];
        foreach ($rows as $row) {
            if ($row['due_cents'] > 0) {
                $lines[] = $row['name'].': '.$row['due'];
            }
        }

        // Money::format joins symbol and number with a non-breaking space; a chat app shows it fine,
        // but a plain space pastes better everywhere.
        return new self($bill, $totals, $rows, $covers, $warning, str_replace("\u{a0}", ' ', implode("\n", $lines)));
    }
}
