<?php

namespace App\Modules\Budget\Support;

use App\Modules\Budget\Enums\ItemKind;
use App\Support\Money;

/**
 * Reads rows copied from a spreadsheet and pasted as text (one row per line, cells separated by tabs).
 * Pure: it only says what the rows mean, or why one cannot be read. Nothing is saved here.
 *
 * Budget:    Descripción | Unidades | Valor unidad | Total | Tipo | Dueño | Categoría
 * Expenses:  Fecha | Descripción | Categoría | Monto | Tipo | Dueño | Ítem del presupuesto
 */
final class PasteImport
{
    /**
     * @return array{rows: list<array{description: string, units: int, unit_cents: int, kind: ItemKind, owner: ?string, category: string}>, errors: list<string>}
     */
    public static function items(string $text): array
    {
        $rows = $errors = [];

        foreach (self::lines($text) as $number => $cells) {
            [$description, $units, $unit, $total, $kind, $owner, $category] = array_pad($cells, 7, '');

            // The header and the "TOTAL MENSUAL" row of the sheet come along when the whole table is copied.
            if ($description === '' || self::isHeader($units) || self::isTitle($cells)) {
                continue;
            }

            $unitCents = Money::parseLocal($unit);
            $unitsRead = $units === '' ? 100 : self::decimal($units);
            if ($unitCents === null && ($totalCents = Money::parseLocal($total)) !== null) {
                // Only the total was filled in: one unit of that value.
                [$unitsRead, $unitCents] = [100, $totalCents];
            }

            $problem = match (true) {
                $unitCents === null => "no se entiende el valor «{$unit}»",
                $unitsRead === null || $unitsRead <= 0 => "no se entienden las unidades «{$units}»",
                $category === '' => 'falta la categoría',
                $kind !== '' && ItemKind::fromLabel($kind) === null => "el tipo «{$kind}» no es Fijo, Variable ni Provisión",
                default => null,
            };

            if ($problem) {
                $errors[] = "Fila {$number} ({$description}): {$problem}.";

                continue;
            }

            $rows[] = [
                'description' => $description, 'units' => $unitsRead, 'unit_cents' => $unitCents,
                'kind' => ItemKind::fromLabel($kind) ?? ItemKind::Fixed, 'owner' => $owner === '' ? null : $owner, 'category' => $category,
            ];
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * @param  string|null  $period  the month the rows are charged to ("2026-06"): gives the year to dates
     *                               pasted without one
     * @return array{rows: list<array{date: string, description: string, category: string, cents: int, kind: ItemKind, owner: ?string, item: ?string}>, errors: list<string>}
     */
    public static function expenses(string $text, ?string $period = null): array
    {
        $rows = $errors = [];

        foreach (self::lines($text) as $number => $cells) {
            [$date, $description, $category, $amount, $kind, $owner, $item] = array_pad($cells, 7, '');

            if (($date === '' && $description === '') || self::isHeader($amount) || self::isTitle($cells)) {
                continue;
            }

            $day = self::date($date, $period);
            $cents = Money::parseLocal($amount);

            $problem = match (true) {
                $day === null => "no se entiende la fecha «{$date}»",
                $description === '' => 'falta la descripción',
                $cents === null || $cents <= 0 => "no se entiende el monto «{$amount}»",
                $category === '' => 'falta la categoría',
                $kind !== '' && ItemKind::fromLabel($kind) === null => "el tipo «{$kind}» no es Fijo, Variable ni Provisión",
                default => null,
            };

            if ($problem) {
                $errors[] = "Fila {$number}".($description === '' ? '' : " ({$description})").": {$problem}.";

                continue;
            }

            $rows[] = [
                'date' => $day, 'description' => $description, 'category' => $category, 'cents' => $cents,
                'kind' => ItemKind::fromLabel($kind) ?? ItemKind::Variable, 'owner' => $owner === '' ? null : $owner, 'item' => $item === '' ? null : $item,
            ];
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * A date as a spreadsheet shows it here: 25/05/2026, 25-05-26, 2026-05-25, or just 25/05. Day first;
     * month first only when the text allows nothing else (05/25/2026).
     *
     * A date without a year (a column formatted "dd/mm") takes the year that leaves it closest to
     * $period: 28/12 charged to January 2027 is December 2026. Without a period it cannot be read.
     */
    public static function date(string $text, ?string $period = null): ?string
    {
        $text = trim($text);

        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $text, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})$#', $text, $m) && Period::valid($period)) {
            [$day, $month] = [(int) $m[1], (int) $m[2]];
            if ($month > 12 && $day <= 12) {
                [$day, $month] = [$month, $day];
            }
            [$periodYear, $periodMonth] = array_map('intval', explode('-', $period));
            // Months apart, wrapped around the year: more than half a year away means the other year.
            $year = $periodYear + match (true) {
                $month - $periodMonth > 6 => -1,
                $periodMonth - $month > 6 => 1,
                default => 0,
            };
        } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2}|\d{4})$#', $text, $m)) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3] + (strlen($m[3]) === 2 ? 2000 : 0)];
            if ($month > 12 && $day <= 12) {
                [$day, $month] = [$month, $day];
            }
        } else {
            return null;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /** "2", "2,5", "2.5" → hundredths; null when it is not a small plain number. */
    private static function decimal(string $text): ?int
    {
        $text = str_replace(',', '.', trim($text));

        return preg_match('/^\d{1,5}(\.\d{1,2})?$/', $text) ? Money::scale($text, 2) : null;
    }

    /** A cell of the header row where a number is expected ("Unidades", "Monto"). */
    private static function isHeader(string $cell): bool
    {
        return preg_match('/^(unidades|monto|valor)\b/i', $cell) === 1;
    }

    /**
     * The title a sheet carries above its table ("PRESUPUESTO MENSUAL", "REGISTRO DE GASTOS · JUNIO 2026")
     * or its total row: a known word and next to nothing else in the row.
     *
     * @param  list<string>  $cells
     */
    private static function isTitle(array $cells): bool
    {
        $filled = array_values(array_filter($cells, fn (string $cell): bool => $cell !== ''));

        return count($filled) < 3 && preg_match('/^(presupuesto|registro|total)\b/iu', $filled[0] ?? '') === 1;
    }

    /** What a spreadsheet puts on the clipboard for one cell: maybe quoted, with the inner quotes doubled. */
    private static function cell(string $cell): string
    {
        $cell = preg_replace('/^[\s\x{a0}]+|[\s\x{a0}]+$/u', '', $cell) ?? '';

        if (strlen($cell) >= 2 && $cell[0] === '"' && $cell[-1] === '"') {
            $cell = preg_replace('/^[\s\x{a0}]+|[\s\x{a0}]+$/u', '', str_replace('""', '"', substr($cell, 1, -1))) ?? '';
        }

        return $cell;
    }

    /**
     * @return array<int, list<string>> line number (from 1) => trimmed cells; blank lines are left out
     */
    private static function lines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $index => $line) {
            if (trim($line) !== '') {
                $lines[$index + 1] = array_map(self::cell(...), explode("\t", $line));
            }
        }

        // The selection may start one column to the left of the table: drop a first column that is empty all the way down.
        while ($lines && ! array_filter($lines, fn (array $cells): bool => ($cells[0] ?? '') !== '' || count($cells) < 2)) {
            $lines = array_map(fn (array $cells): array => array_slice($cells, 1), $lines);
        }

        return $lines;
    }
}
