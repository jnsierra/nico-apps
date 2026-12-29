<?php

namespace App\Modules\Trips\Filament\Resources\Trips\Pages;

use App\Modules\Trips\Filament\Resources\Trips\TripResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Enums\ContentTabPosition;
use Filament\Support\Icons\Heroicon;

/** Where a trip is typed in: expenses, payments, participants and the trip's own data, one tab each. */
class EditTrip extends EditRecord
{
    protected static string $resource = TripResource::class;

    /** Position of "Por aprobar" in TripResource::getRelations(), as the tab's key in the URL. */
    public const PROPOSALS_TAB = '3';

    protected static ?string $navigationLabel = 'Gastos y datos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    /** Opens on the expenses tab, not on the trip's own data (which comes last and rarely changes). */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->activeRelationManager ??= '0';
    }

    public function getTitle(): string
    {
        return $this->getRecord()->name;
    }

    public function getBreadcrumb(): string
    {
        return 'Gastos y datos';
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'Datos del '.$this->getRecord()->kind->noun();
    }

    public function getContentTabPosition(): ?ContentTabPosition
    {
        return ContentTabPosition::After;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->modalHeading(fn (): string => 'Borrar el '.$this->getRecord()->kind->noun())
                ->modalDescription('Se borran también sus participantes, gastos y pagos. No se puede deshacer.'),
        ];
    }

    protected function getRedirectUrl(): ?string
    {
        return null;
    }
}
