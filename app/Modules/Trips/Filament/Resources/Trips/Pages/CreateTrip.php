<?php

namespace App\Modules\Trips\Filament\Resources\Trips\Pages;

use App\Modules\Trips\Filament\Resources\Trips\TripResource;
use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Trip;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateTrip extends CreateRecord
{
    protected static string $resource = TripResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        $people = $data['people'] ?? [];
        unset($data['people']);

        return DB::transaction(function () use ($data, $people): Trip {
            $trip = Trip::create($data);
            foreach ($people as $person) {
                // Whoever was "me" in another trip is "me" in this one.
                $trip->participants()->create(['person_id' => $person, 'is_me' => Participant::where('person_id', $person)->where('is_me', true)->exists()]);
            }

            return $trip;
        });
    }

    /** Straight to where expenses, and what each participant pays for, are typed in. */
    protected function getRedirectUrl(): string
    {
        return TripResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
