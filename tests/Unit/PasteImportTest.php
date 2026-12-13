<?php

namespace Tests\Unit;

use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Support\PasteImport;
use PHPUnit\Framework\TestCase;

class PasteImportTest extends TestCase
{
    public function test_the_budget_sheet_pasted_whole_with_header_and_total(): void
    {
        $text = implode("\n", [
            "Descripción\tUnidades\tValor Unidad\tTotal\tTipo de Gasto\tDueño\tCategoría\tPagado Junio",
            "Mercado\t2\t$ 600.000\t$ 1.200.000\tFijo\tAmbos\tAlimentación\tPagado",
            "Seguro del carro\t1\t200000\t200000\tProvisión\tAna\tTransporte\tPendiente",
            "Salidas\t1,5\t200.000\t300.000\tVariable\tAmbos\tOcio",
            '',
            "TOTAL MENSUAL\t\t\t1.700.000",
        ]);

        $result = PasteImport::items($text);

        $this->assertSame([], $result['errors']);
        $this->assertSame([
            ['description' => 'Mercado', 'units' => 200, 'unit_cents' => 60000000, 'kind' => ItemKind::Fixed, 'owner' => 'Ambos', 'category' => 'Alimentación'],
            ['description' => 'Seguro del carro', 'units' => 100, 'unit_cents' => 20000000, 'kind' => ItemKind::Provision, 'owner' => 'Ana', 'category' => 'Transporte'],
            ['description' => 'Salidas', 'units' => 150, 'unit_cents' => 20000000, 'kind' => ItemKind::Variable, 'owner' => 'Ambos', 'category' => 'Ocio'],
        ], $result['rows']);
    }

    public function test_a_budget_row_with_only_the_total_is_one_unit(): void
    {
        $result = PasteImport::items("Plataformas\t\t\t31.000\t\t\tOcio");

        $this->assertSame(['description' => 'Plataformas', 'units' => 100, 'unit_cents' => 3100000, 'kind' => ItemKind::Fixed, 'owner' => null, 'category' => 'Ocio'], $result['rows'][0]);
    }

    public function test_budget_rows_that_cannot_be_read_are_named_by_their_line(): void
    {
        $result = PasteImport::items(implode("\n", [
            "Mercado\t2\tmucho\t\tFijo\tAmbos\tAlimentación",
            "Arriendo\t1\t1800000\t1800000\tFijo\tAmbos\t",
            "Gimnasio\t1\t120000\t120000\tMensual\tAna\tOcio",
            "Gasolina\tdos\t150000\t\tFijo\tAmbos\tTransporte",
            "Curso\t1\t200000\t200000\tFijo\tLuis\tOcio",
        ]));

        $this->assertCount(1, $result['rows']);
        $this->assertSame([
            'Fila 1 (Mercado): no se entiende el valor «mucho».',
            'Fila 2 (Arriendo): falta la categoría.',
            'Fila 3 (Gimnasio): el tipo «Mensual» no es Fijo, Variable, Provisión ni Ahorro.',
            'Fila 4 (Gasolina): no se entienden las unidades «dos».',
        ], $result['errors']);
    }

    public function test_an_expense_sheet_selected_from_one_column_too_far_left(): void
    {
        $text = implode("\r\n", [
            "\tFecha\tDescripción\tCategoría\tMonto\tTipo\tDueño\tÍtem Presupuesto",
            "\t28/05/2026\tArriendo junio\tHogar\t$ 1.800.000\tFijo\tAmbos\tArriendo",
            "\t3/6/26\tGasolina \tTransporte\t148000\tVariable\tAmbos\t",
            "\t2026-06-20\tLibro\tOcio\t79.001,50\t\tAna",
        ]);

        $result = PasteImport::expenses($text);

        $this->assertSame([], $result['errors']);
        $this->assertSame([
            ['date' => '2026-05-28', 'description' => 'Arriendo junio', 'category' => 'Hogar', 'cents' => 180000000, 'kind' => ItemKind::Fixed, 'owner' => 'Ambos', 'item' => 'Arriendo'],
            ['date' => '2026-06-03', 'description' => 'Gasolina', 'category' => 'Transporte', 'cents' => 14800000, 'kind' => ItemKind::Variable, 'owner' => 'Ambos', 'item' => null],
            ['date' => '2026-06-20', 'description' => 'Libro', 'category' => 'Ocio', 'cents' => 7900150, 'kind' => ItemKind::Variable, 'owner' => 'Ana', 'item' => null],
        ], $result['rows']);
    }

    public function test_expense_rows_that_cannot_be_read(): void
    {
        $result = PasteImport::expenses(implode("\n", [
            "ayer\tAlmuerzo\tAlimentación\t27000",
            "31/02/2026\tAlmuerzo\tAlimentación\t27000",
            "08/06/2026\t\tAlimentación\t27000",
            "08/06/2026\tAlmuerzo\tAlimentación\t0",
            "08/06/2026\tAlmuerzo\t\t27000",
            "08/06/2026\tAlmuerzo\tAlimentación\t27000\tRaro",
        ]));

        $this->assertSame([], $result['rows']);
        $this->assertSame([
            'Fila 1 (Almuerzo): no se entiende la fecha «ayer».',
            'Fila 2 (Almuerzo): no se entiende la fecha «31/02/2026».',
            'Fila 3: falta la descripción.',
            'Fila 4 (Almuerzo): no se entiende el monto «0».',
            'Fila 5 (Almuerzo): falta la categoría.',
            'Fila 6 (Almuerzo): el tipo «Raro» no es Fijo, Variable, Provisión ni Ahorro.',
        ], $result['errors']);
    }

    public function test_dates_are_read_day_first(): void
    {
        $this->assertSame('2026-06-05', PasteImport::date('05/06/2026'));
        $this->assertSame('2026-06-05', PasteImport::date('5-6-26'));
        $this->assertSame('2026-06-05', PasteImport::date('5.6.2026'));
        $this->assertSame('2026-05-25', PasteImport::date('05/25/2026')); // only month-first makes sense
        $this->assertSame('2026-06-05', PasteImport::date('2026-06-05'));
        $this->assertNull(PasteImport::date('46167'));
        $this->assertNull(PasteImport::date('25/13/2026'));
        $this->assertNull(PasteImport::date(''));
    }

    public function test_a_date_without_a_year_takes_it_from_the_month_it_is_charged_to(): void
    {
        $this->assertSame('2026-05-25', PasteImport::date('25/05', '2026-06'));
        $this->assertSame('2026-06-30', PasteImport::date('30/6', '2026-06'));
        $this->assertSame('2026-12-28', PasteImport::date('28/12', '2027-01'));
        $this->assertSame('2027-01-02', PasteImport::date('02/01', '2026-12'));
        $this->assertSame('2026-05-25', PasteImport::date('05/25', '2026-06'));
        $this->assertSame('2024-02-29', PasteImport::date('29/02', '2024-03'));
        $this->assertNull(PasteImport::date('29/02', '2026-03'));
        $this->assertNull(PasteImport::date('25/05'));
        $this->assertNull(PasteImport::date('25/05', 'junio'));
        // A full date keeps its own year, whatever the month chosen.
        $this->assertSame('2025-06-01', PasteImport::date('01/06/2025', '2026-06'));
    }

    public function test_a_whole_sheet_pasted_with_its_title_quotes_and_odd_characters(): void
    {
        $text = implode("\n", [
            "  REGISTRO DE GASTOS  ·  JUNIO 2026\t\t\t\t3.259.501",
            "Fecha\tDescripción\tCategoría\tMonto\tTipo\tDueño\tÍtem Presupuesto",
            "25/05\t\"Sensor \"\"de movimiento\"\" del patio\"\tHogar\t60.000\tVariable\tAmbos\t",
            "26/05\t¿Almuerzo? «especial»\tAlimentación\t\u{a0}26,000 \tVariable\tAna",
        ]);

        $result = PasteImport::expenses($text, '2026-06');

        $this->assertSame([], $result['errors']);
        $this->assertSame(['Sensor "de movimiento" del patio', '¿Almuerzo? «especial»'], array_column($result['rows'], 'description'));
        $this->assertSame(['2026-05-25', '2026-05-26'], array_column($result['rows'], 'date'));
        $this->assertSame([6000000, 2600000], array_column($result['rows'], 'cents'));

        $budget = PasteImport::items("PRESUPUESTO MENSUAL\nDescripción\tUnidades\tValor Unidad\tTotal\tTipo de Gasto\tDueño\tCategoría\n¡Mercado!\t2\t600,000\t1,200,000\tFijo\tAmbos\tAlimentación\nTOTAL MENSUAL\t\t\t1,200,000");

        $this->assertSame([], $budget['errors']);
        $this->assertSame([['¡Mercado!', 200, 60000000]], array_map(fn (array $row): array => [$row['description'], $row['units'], $row['unit_cents']], $budget['rows']));
    }

    public function test_kinds_are_read_with_or_without_accents(): void
    {
        $this->assertSame(ItemKind::Provision, ItemKind::fromLabel(' provision '));
        $this->assertSame(ItemKind::Provision, ItemKind::fromLabel('Provisión'));
        $this->assertSame(ItemKind::Savings, ItemKind::fromLabel('ahorro'));
        $this->assertSame(ItemKind::Fixed, ItemKind::fromLabel('FIJO'));
        $this->assertNull(ItemKind::fromLabel(''));
    }

    public function test_nothing_pasted_gives_nothing(): void
    {
        $this->assertSame(['rows' => [], 'errors' => []], PasteImport::items("\n \n"));
        $this->assertSame(['rows' => [], 'errors' => []], PasteImport::expenses(''));
    }
}
