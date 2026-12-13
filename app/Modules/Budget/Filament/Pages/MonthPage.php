<?php

namespace App\Modules\Budget\Filament\Pages;

use App\Modules\Budget\Filament\Resources\Expenses\ExpenseResource;
use App\Modules\Budget\Filament\Resources\Items\ItemResource;
use App\Modules\Budget\Models\Expense;
use App\Modules\Budget\Models\Item;
use App\Modules\Budget\Support\MonthSummary;
use App\Modules\Budget\Support\Period;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * One month against the budget: what was planned, what was spent, what is still to be paid and how
 * each person comes out. Nothing here is stored: it is computed from the budget and the expenses.
 */
class MonthPage extends Page
{
    protected string $view = 'budget.month';

    protected static ?string $slug = 'presupuesto';

    protected static ?string $navigationLabel = 'Resumen del mes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartPie;

    protected static string|UnitEnum|null $navigationGroup = 'Presupuesto';

    protected static ?int $navigationSort = 1;

    /** "2026-06"; in the address as ?mes=2026-06. */
    #[Url(as: 'mes')]
    public ?string $period = null;

    public function mount(): void
    {
        if (! Period::valid($this->period)) {
            $this->period = Period::default();
        }
    }

    public function getTitle(): string
    {
        return Period::label($this->period());
    }

    public function getSubheading(): ?string
    {
        return 'Presupuesto contra lo gastado en el mes';
    }

    /** The address can be edited by hand: never trust it past mount(). */
    private function period(): string
    {
        return Period::valid($this->period) ? $this->period : Period::default();
    }

    protected function getViewData(): array
    {
        $period = $this->period();

        return [
            'summary' => MonthSummary::for($period),
            'expensesUrl' => ExpenseResource::getUrl('index', ['filters' => ['period' => ['value' => $period]]]),
            'itemsUrl' => ItemResource::getUrl('index'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('previousMonth')->label(Period::label(Period::shift($this->period(), -1)))
                ->icon(Heroicon::OutlinedChevronLeft)->color('gray')
                ->action(fn () => $this->period = Period::shift($this->period(), -1)),
            Action::make('nextMonth')->label(Period::label(Period::shift($this->period(), 1)))
                ->icon(Heroicon::OutlinedChevronRight)->iconPosition('after')->color('gray')
                ->action(fn () => $this->period = Period::shift($this->period(), 1)),
            $this->expenseAction('addExpense')->label('Agregar gasto')->icon(Heroicon::OutlinedPlus),
        ];
    }

    /** Next to a budget line still to be paid: the expense form with that line already chosen. */
    public function payItemAction(): Action
    {
        return $this->expenseAction('payItem')->label('Registrar')->icon(Heroicon::OutlinedCheck)->size('sm')->color('gray');
    }

    private function expenseAction(string $name): Action
    {
        return Action::make($name)
            ->modalHeading('Agregar gasto')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('2xl')
            ->fillForm(function (array $arguments): array {
                $item = Item::find($arguments['item'] ?? null);

                return [
                    'spent_on' => today()->toDateString(),
                    'period' => $this->period(),
                    'kind' => $item?->kind->value ?? 'variable',
                    'person_id' => (int) $item?->person_id,
                ] + ($item ? [
                    'budget_item_id' => $item->id,
                    'description' => $item->description,
                    'category_id' => $item->category_id,
                    'amount' => (float) $item->unit_amount,
                ] : []);
            })
            ->schema(ExpenseResource::fields())
            ->action(function (array $data): void {
                Expense::record($data);
                Notification::make()->title('Gasto guardado')->success()->send();
            });
    }
}
