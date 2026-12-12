<?php

namespace App\Modules\Dining\Filament\Resources\Bills\Pages;

use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBills extends ListRecords
{
    protected static string $resource = BillResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nueva cuenta')];
    }
}
