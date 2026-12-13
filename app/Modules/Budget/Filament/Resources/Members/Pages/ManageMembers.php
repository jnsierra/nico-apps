<?php

namespace App\Modules\Budget\Filament\Resources\Members\Pages;

use App\Modules\Budget\Filament\Resources\Members\MemberResource;
use App\Modules\Budget\Models\Member;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageMembers extends ManageRecords
{
    protected static string $resource = MemberResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Agregar familiar')->modalWidth('md')
                ->mutateDataUsing(fn (array $data): array => $data + ['sort_order' => (int) Member::max('sort_order') + 1]),
        ];
    }
}
