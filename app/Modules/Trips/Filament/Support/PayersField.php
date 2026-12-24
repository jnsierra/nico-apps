<?php

namespace App\Modules\Trips\Filament\Support;

use App\Filament\Support\MoneyInput;
use App\Filament\Support\MoneyStateCast;
use App\Modules\Trips\Support\Split;
use App\Support\Money;
use Closure;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;

/**
 * Who paid an expense: one person, or several with what each one put in. Used where an expense is
 * written and where one sent by a participant is approved. The form needs its total in "amount".
 */
final class PayersField
{
    /** Fields of the form that are not columns. */
    public const FIELDS = ['several_payers', 'payers'];

    /**
     * @param  string  $single  field with the only payer ("paid_by_id")
     * @param  array<int, string>  $participants  id => name, the fund included
     * @param  Closure(Get): string  $currency  read from the form's own level
     * @return list<Component>
     */
    public static function make(string $single, string $label, array $participants, Closure $currency, ?int $default = null): array
    {
        $several = fn (Get $get): bool => (bool) $get('several_payers');

        return [
            Select::make($single)->label($label)
                ->options($participants)
                ->default($default)
                ->hidden($several)
                ->required(),
            Toggle::make('several_payers')->label('Lo pagaron entre varios')
                ->default(false)->live()->columnSpanFull()
                // Starts from whoever was chosen as the only payer.
                ->afterStateUpdated(function (?bool $state, Get $get, Set $set) use ($single): void {
                    if ($state && self::read($get('payers')) === []) {
                        $set('payers', [
                            (string) Str::uuid() => ['participant_id' => $get($single), 'amount' => null],
                            (string) Str::uuid() => ['participant_id' => null, 'amount' => null],
                        ]);
                    }
                }),
            Repeater::make('payers')->label('Quiénes pagaron')
                ->visible($several)
                ->columns(2)
                ->schema([
                    Select::make('participant_id')->label('Quién')->options($participants)->required()
                        ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                    MoneyInput::make('amount', fn (Get $get): string => (string) $get('../../currency') ?: $currency($get))
                        ->label('Cuánto puso')->required()->minValue(0.01)->live(onBlur: true),
                ])
                ->defaultItems(0)
                ->minItems(2)
                ->maxItems(count($participants))
                ->reorderable(false)
                ->addActionLabel('Agregar a alguien')
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $currency): void {
                    $given = array_sum(Split::parse(self::read($get('payers'))));
                    $total = self::total($get);

                    if ($total !== null && $given !== $total) {
                        $fail(Split::payersMismatch($given, $total, $currency($get)));
                    }
                })
                ->columnSpanFull(),
            Text::make(fn (Get $get): string => SplitEditor::status(
                self::total($get),
                Split::parse(self::read($get('payers'))),
                fn (int $cents): string => Money::format($cents, $currency($get)),
                'Pagado',
            ))->visible($several)->columnSpanFull(),
        ];
    }

    /**
     * What the fields start with for an expense that already has its payers.
     *
     * @param  array<int, string>  $payers  participant id => amount; empty = only one
     */
    public static function state(array $payers): array
    {
        return [
            'several_payers' => $payers !== [],
            'payers' => collect($payers)->map(fn (string $amount, int $id): array => ['participant_id' => $id, 'amount' => $amount])->values()->all(),
        ];
    }

    /**
     * What was typed, as participant id => amount; null when only one person paid.
     *
     * @return array<int, mixed>|null
     */
    public static function values(array $data): ?array
    {
        return empty($data['several_payers']) ? null : self::read($data['payers'] ?? null);
    }

    /**
     * The rows as participant id => plain decimal. Read as a group, a money field gives what the browser
     * shows ("120.000"), so each amount goes through its cast.
     *
     * @return array<int, mixed>
     */
    private static function read(mixed $rows): array
    {
        $amounts = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (filled($row['participant_id'] ?? null) && filled($row['amount'] ?? null)) {
                $amounts[(int) $row['participant_id']] = (new MoneyStateCast)->get($row['amount']);
            }
        }

        return $amounts;
    }

    private static function total(Get $get): ?int
    {
        return is_numeric($get('amount')) ? Money::toCents($get('amount')) : null;
    }
}
