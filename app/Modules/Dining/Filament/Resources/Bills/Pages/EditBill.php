<?php

namespace App\Modules\Dining\Filament\Resources\Bills\Pages;

use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use App\Modules\Dining\Models\Payment;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Enums\ContentTabPosition;
use Filament\Support\Icons\Heroicon;

/** Where a bill is typed in: its value, the tip and who is at the table. */
class EditBill extends EditRecord
{
    protected static string $resource = BillResource::class;

    protected static ?string $navigationLabel = 'Datos de la cuenta';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    /** An itemized bill opens on its invoice lines: that is what gets typed, the rest rarely changes. */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        if ($this->getRecord()->isItemized()) {
            $this->activeRelationManager ??= '0';
        }
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return $this->getRecord()->isItemized();
    }

    public function getContentTabLabel(): ?string
    {
        return 'Cuenta y comensales';
    }

    public function getContentTabPosition(): ?ContentTabPosition
    {
        return ContentTabPosition::After;
    }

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
                ->modalDescription('Se borran también sus comensales y los pagos registrados. No se puede deshacer.'),
        ];
    }

    /**
     * A diner with payments on record cannot be taken off the list: the database would refuse, and the
     * accounts would lose money that really moved. Say so before saving anything.
     */
    protected function beforeSave(): void
    {
        $kept = [];
        foreach (array_keys($this->data['diners'] ?? []) as $key) {
            if (preg_match('/^record-(\d+)$/', (string) $key, $match)) {
                $kept[] = (int) $match[1];
            }
        }

        $blocked = $this->getRecord()->diners()->whereNotIn('id', $kept)
            ->where(fn ($query) => $query
                ->whereIn('id', Payment::where('bill_id', $this->getRecord()->id)->select('diner_id'))
                ->orWhereIn('id', Payment::where('bill_id', $this->getRecord()->id)->whereNotNull('to_diner_id')->select('to_diner_id')))
            ->pluck('name');

        if ($blocked->isNotEmpty()) {
            Notification::make()->danger()
                ->title('No se puede quitar a '.$blocked->join(', ', ' ni a '))
                ->body('Tiene pagos registrados en esta cuenta. Quita primero esos pagos en «Reparto», o déjalo en la lista y desmarca «Paga».')
                ->persistent()->send();

            $this->halt();
        }
    }

    protected function getRedirectUrl(): string
    {
        return BillResource::getUrl('split', ['record' => $this->getRecord()]);
    }
}
