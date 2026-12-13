<?php

namespace App\Modules\Dining\Filament\Resources\Bills\Pages;

use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBill extends CreateRecord
{
    protected static string $resource = BillResource::class;

    protected static bool $canCreateAnother = false;

    /** Straight to the answer, who pays how much; or to where the invoice is typed in, line by line. */
    protected function getRedirectUrl(): string
    {
        return BillResource::getUrl($this->getRecord()->isItemized() ? 'edit' : 'split', ['record' => $this->getRecord()]);
    }
}
