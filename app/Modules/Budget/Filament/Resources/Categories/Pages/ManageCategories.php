<?php

namespace App\Modules\Budget\Filament\Resources\Categories\Pages;

use App\Modules\Budget\Filament\Resources\Categories\CategoryResource;
use App\Modules\Budget\Models\Category;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCategories extends ManageRecords
{
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Agregar categoría')->modalWidth('md')
                ->mutateDataUsing(fn (array $data): array => $data + ['sort_order' => (int) Category::max('sort_order') + 1]),
        ];
    }
}
