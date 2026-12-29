<?php

namespace App\Modules\Crossings\Filament\Resources\Crossings\Pages;

use App\Modules\Crossings\Filament\Resources\Crossings\CrossingResource;
use App\Modules\Crossings\Models\Crossing;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListCrossings extends ListRecords
{
    protected static string $resource = CrossingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newCrossing')
                ->label('Nuevo cruce')
                ->icon(Heroicon::OutlinedPlus)
                ->modalHeading('Cruzar cuentas')
                ->modalDescription('Los saldos de estos eventos se suman por persona, para que cada quien haga las menos transferencias posibles. Los eventos quedan en ceros cuando todos hayan pagado.')
                ->modalSubmitActionLabel('Crear')
                ->modalWidth('xl')
                ->fillForm(fn (): array => ['name' => 'Cruce del '.today()->translatedFormat('j M Y'), 'events' => []])
                ->schema(fn (): array => CrossingResource::fields())
                ->action(function (array $data): void {
                    $crossing = CrossingResource::save(new Crossing, $data);
                    $this->redirect(CrossingResource::getUrl('view', ['record' => $crossing]));
                }),
        ];
    }
}
