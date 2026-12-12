<?php

namespace App\Modules\Trips\Filament\Support;

use App\Modules\Trips\Support\Split;
use App\Support\Money;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

/**
 * The "repartidor": one row per person with what they get of a sum, a line saying how much is still
 * to hand out, and a button that gives the rest to the rows left empty. Used wherever money (or a
 * percentage) is divided by hand: an expense, a payment to several people, the common fund.
 */
final class SplitEditor
{
    /**
     * @param  string  $path  state path of the values: "{$path}.{participant id}"
     * @param  array<int, string>  $people  id => name, in display order
     * @param  Closure(Get): ?int  $total  hundredths to hand out; null while it is not known
     * @param  Closure(int, Get): string  $format  hundredths → text ("$ 1.000", "25 %")
     * @param  array<int, int>|Closure(Get): array<int, int>  $weights  id => weight used to hand out the rest
     *                                                                  among empty rows
     * @param  (Closure(Get, int): bool)|null  $hidden  rows that do not apply right now (e.g. whoever pays)
     * @return list<Component>
     */
    public static function make(string $path, array $people, Closure $total, Closure $format, array|Closure $weights, ?Closure $hidden = null): array
    {
        return [
            Grid::make(['default' => 2, 'sm' => 3])->columnSpanFull()->schema(
                collect($people)->map(fn (string $name, int $id) => TextInput::make("{$path}.{$id}")
                    ->label($name)->numeric()->minValue(0)->step(0.01)->live(onBlur: true)
                    ->hidden(fn (Get $get): bool => $hidden !== null && $hidden($get, $id)))->values()->all(),
            ),
            Text::make(fn (Get $get): string => self::status($total($get), Split::parse($get($path)), fn (int $v): string => $format($v, $get)))
                ->columnSpanFull(),
            Actions::make([
                Action::make(self::actionName($path))
                    ->label('Repartir el resto')
                    ->icon(Heroicon::OutlinedArrowsPointingOut)
                    ->size('sm')
                    ->color('gray')
                    ->action(function (Get $schemaGet, Set $schemaSet) use ($path, $total, $weights): void {
                        if (($sum = $total($schemaGet)) === null) {
                            return;
                        }

                        $weights = $weights instanceof Closure ? $weights($schemaGet) : $weights;

                        foreach (Split::spreadRest($sum, Split::parse($schemaGet($path)), $weights) as $id => $value) {
                            $schemaSet("{$path}.{$id}", self::input($value));
                        }
                    }),
            ])->key(self::actionsKey($path))->columnSpanFull(),
        ];
    }

    public static function actionName(string $path): string
    {
        return 'spread_'.str_replace('.', '_', $path);
    }

    public static function actionsKey(string $path): string
    {
        return str_replace('.', '_', $path).'_actions';
    }

    /** "Repartido $ 80.000 de $ 100.000 · faltan $ 20.000". */
    public static function status(?int $total, array $parsed, Closure $format, string $verb = 'Repartido'): string
    {
        $given = array_sum($parsed);

        if ($total === null) {
            return $verb.': '.$format($given);
        }

        $left = $total - $given;

        return $verb.' '.$format($given).' de '.$format($total).' · '.match (true) {
            $left === 0 => 'cuadra',
            $left > 0 => 'faltan '.$format($left),
            default => 'sobran '.$format(-$left),
        };
    }

    /** Hundredths → the number a numeric input shows (150050 → 1500.5). */
    public static function input(int $hundredths): float
    {
        return (float) Money::fromCents($hundredths);
    }

    /**
     * Values for the inputs of a form: every person gets a key, null where there is nothing.
     *
     * @param  array<int, string>  $people
     * @param  array<int, int>  $parsed
     * @return array<int, float|null>
     */
    public static function state(array $people, array $parsed): array
    {
        return collect($people)->map(fn (string $name, int $id): ?float => isset($parsed[$id]) ? self::input($parsed[$id]) : null)->all();
    }
}
