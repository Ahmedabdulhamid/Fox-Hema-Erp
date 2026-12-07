<?php

namespace App\Modules\Products\Filament\Resources\Colors\Pages;

use App\Filament\ActionMenu;
use App\Modules\MasterData\Filament\MasterDataActions;
use App\Modules\Products\Filament\Resources\Colors\ColorResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListColors extends ListRecords
{
    protected static string $resource = ColorResource::class;

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([
            CreateAction::make(),
            ...MasterDataActions::headerActions('colors'),
        ])];
    }
}
