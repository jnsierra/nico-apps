<?php

namespace App\Modules\Trips\Filament\Resources\Trips\Pages;

use App\Modules\Trips\Filament\Resources\Trips\TripResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTrips extends ListRecords
{
    protected static string $resource = TripResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nuevo viaje o evento')];
    }
}
