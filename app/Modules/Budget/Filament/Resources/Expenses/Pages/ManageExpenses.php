<?php

namespace App\Modules\Budget\Filament\Resources\Expenses\Pages;

use App\Modules\Budget\Filament\Resources\Expenses\ExpenseResource;
use App\Modules\Budget\Filament\Support\ImportAction;
use App\Modules\Budget\Models\Expense;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageExpenses extends ManageRecords
{
    protected static string $resource = ExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [ImportAction::expenses(), CreateAction::make()->label('Agregar gasto')->modalWidth('2xl')
            ->using(fn (array $data): Expense => Expense::record($data))];
    }
}
