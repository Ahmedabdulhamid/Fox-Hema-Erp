<?php

namespace App\Modules\Taxes\Filament\Resources\Taxes\Pages;

use App\Filament\ActionMenu;
use App\Modules\MasterData\Filament\MasterDataActions;
use App\Modules\Taxes\Filament\Resources\Taxes\TaxResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTaxes extends ListRecords
{
    protected static string $resource = TaxResource::class;

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([CreateAction::make(), ...MasterDataActions::headerActions('taxes')])];
    }
}
