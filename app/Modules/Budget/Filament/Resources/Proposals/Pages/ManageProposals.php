<?php

namespace App\Modules\Budget\Filament\Resources\Proposals\Pages;

use App\Modules\Budget\Filament\Resources\Proposals\ProposalResource;
use Filament\Resources\Pages\ManageRecords;

class ManageProposals extends ManageRecords
{
    protected static string $resource = ProposalResource::class;
}
