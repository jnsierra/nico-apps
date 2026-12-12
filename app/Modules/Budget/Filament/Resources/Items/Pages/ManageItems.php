<?php

namespace App\Modules\Budget\Filament\Resources\Items\Pages;

use App\Modules\Budget\Filament\Resources\Items\ItemResource;
use App\Modules\Budget\Filament\Support\ImportAction;
use App\Modules\Budget\Models\Item;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageItems extends ManageRecords
{
    protected static string $resource = ItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportAction::items(),
            CreateAction::make()->label('Agregar ítem')->modalWidth('2xl')
                // New lines go to the end of the list.
                ->mutateDataUsing(fn (array $data): array => $data + ['sort_order' => (int) Item::max('sort_order') + 1]),
        ];
    }
}
