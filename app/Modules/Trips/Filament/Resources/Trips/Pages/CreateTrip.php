<?php

namespace App\Modules\Trips\Filament\Resources\Trips\Pages;

use App\Modules\Trips\Filament\Resources\Trips\TripResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTrip extends CreateRecord
{
    protected static string $resource = TripResource::class;

    protected static bool $canCreateAnother = false;

    /** A new trip has nobody in it yet: go straight to where participants and expenses are added. */
    protected function getRedirectUrl(): string
    {
        return TripResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
