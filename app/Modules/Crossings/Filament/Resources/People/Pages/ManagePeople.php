<?php

namespace App\Modules\Crossings\Filament\Resources\People\Pages;

use App\Modules\Crossings\Filament\Pages\MappingPage;
use App\Modules\Crossings\Filament\Resources\People\PersonResource;
use App\Support\Accounts\EventSource;
use App\Support\Accounts\EventSources;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManagePeople extends ManageRecords
{
    protected static string $resource = PersonResource::class;

    protected function getHeaderActions(): array
    {
        $unassigned = array_sum(array_map(fn (EventSource $source): int => $source->unassigned(), app(EventSources::class)->sources()));

        return [
            Action::make('mapping')->label('Quién es quién por evento')->icon(Heroicon::OutlinedIdentification)->color('gray')
                ->badge($unassigned ?: null)->badgeColor('warning')
                ->tooltip($unassigned ? 'Participantes de antes de esta lista que falta unir a una persona' : null)
                ->url(MappingPage::getUrl()),
            CreateAction::make()->label('Agregar persona')->modalWidth('lg'),
        ];
    }
}
