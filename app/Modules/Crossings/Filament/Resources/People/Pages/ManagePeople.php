<?php

namespace App\Modules\Crossings\Filament\Resources\People\Pages;

use App\Modules\Crossings\Filament\Resources\People\PersonResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePeople extends ManageRecords
{
    protected static string $resource = PersonResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Agregar persona')->modalWidth('lg')];
    }
}
