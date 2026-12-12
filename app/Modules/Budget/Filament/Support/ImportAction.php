<?php

namespace App\Modules\Budget\Filament\Support;

use App\Modules\Budget\Support\Importer;
use App\Modules\Budget\Support\PasteImport;
use App\Modules\Budget\Support\Period;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * "Importar": rows copied in a spreadsheet and pasted here. The text is read on validation; if any row
 * cannot be read nothing is saved and the form says which ones.
 */
final class ImportAction
{
    private const SHOWN_ERRORS = 8;

    public static function items(): Action
    {
        return self::base('importItems', 'Importar el presupuesto',
            'Copia las filas de tu hoja de presupuesto y pégalas aquí. Columnas, en este orden: Descripción, Unidades, Valor unidad, Total, Tipo, Dueño, Categoría. Las categorías y personas que no existan se crean. Pegar dos veces duplica los ítems.',
            fn (string $text, Get $get): array => PasteImport::items($text),
        )->action(function (array $data): void {
            $count = Importer::items(PasteImport::items($data['rows'])['rows']);
            Notification::make()->title($count === 1 ? '1 ítem importado' : "{$count} ítems importados")->success()->send();
        });
    }

    public static function expenses(): Action
    {
        return self::base('importExpenses', 'Importar gastos',
            'Copia las filas de una hoja de gastos y pégalas aquí. Columnas, en este orden: Fecha, Descripción, Categoría, Monto, Tipo, Dueño, Ítem del presupuesto. Todas se cargan al mes que elijas; una fecha sin año (25/05) toma el año de ese mes. Importa primero el presupuesto, para que cada gasto encuentre su ítem. Pegar dos veces duplica los gastos.',
            fn (string $text, Get $get): array => PasteImport::expenses($text, $get('period')),
            [Select::make('period')->label('Mes al que se cargan')->options(fn (): array => Period::options())
                ->default(fn (): string => Period::default())->required()->selectablePlaceholder(false)],
        )->action(function (array $data): void {
            $count = Importer::expenses(PasteImport::expenses($data['rows'], $data['period'])['rows'], $data['period']);
            // The list may be showing another month: say where they went.
            Notification::make()->title(($count === 1 ? '1 gasto importado' : "{$count} gastos importados").' en '.Period::label($data['period']))->success()->send();
        });
    }

    /** @param  Closure(string, Get): array{rows: list<array>, errors: list<string>}  $read */
    private static function base(string $name, string $heading, string $description, Closure $read, array $before = []): Action
    {
        return Action::make($name)
            ->label('Importar')
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            ->modalHeading($heading)
            ->modalDescription($description)
            ->modalSubmitActionLabel('Importar')
            ->modalWidth('3xl')
            ->schema([
                ...$before,
                Textarea::make('rows')->label('Filas copiadas de Excel')->rows(12)->required()
                    ->extraInputAttributes(['style' => 'font-family: ui-monospace, monospace; font-size: 0.8125rem; white-space: pre; overflow-x: auto;'])
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($read, $get): void {
                        $result = $read((string) $value, $get);

                        if ($result['errors']) {
                            $more = count($result['errors']) - self::SHOWN_ERRORS;
                            $fail('No se importó nada. '.implode(' ', array_slice($result['errors'], 0, self::SHOWN_ERRORS)).($more > 0 ? " Y {$more} más." : ''));
                        } elseif (! $result['rows']) {
                            $fail('No hay ninguna fila que importar. ¿Se copiaron las celdas con sus columnas?');
                        }
                    }),
            ]);
    }
}
