<?php

namespace App\Modules\Budget\Filament\Resources\People\Pages;

use App\Modules\Budget\Filament\Resources\People\PersonResource;
use App\Modules\Budget\Models\Person;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePeople extends ManageRecords
{
    protected static string $resource = PersonResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Agregar persona')->modalWidth('2xl')
                ->mutateDataUsing(fn (array $data): array => $data + ['sort_order' => (int) Person::max('sort_order') + 1]),
        ];
    }
}
