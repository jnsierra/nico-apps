<?php

namespace App\Modules\Dining\Filament\Resources\Bills\Pages;

use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

/** Where a bill is typed in: its value, the tip and who is at the table. */
class EditBill extends EditRecord
{
    protected static string $resource = BillResource::class;

    protected static ?string $navigationLabel = 'Datos de la cuenta';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    public function getTitle(): string
    {
        return $this->getRecord()->name;
    }

    public function getBreadcrumb(): string
    {
        return 'Datos de la cuenta';
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->modalHeading('Borrar la cuenta')
                ->modalDescription('Se borran también sus comensales. No se puede deshacer.'),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return BillResource::getUrl('split', ['record' => $this->getRecord()]);
    }
}
