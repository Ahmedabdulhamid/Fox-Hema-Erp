<?php

namespace App\Modules\Products\Filament\Resources\Sizes\Pages;

use App\Filament\ActionMenu;
use App\Modules\MasterData\Filament\MasterDataActions;
use App\Modules\Products\Filament\Resources\Sizes\SizeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListSizes extends ListRecords
{
    protected static string $resource = SizeResource::class;

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([
            CreateAction::make(),
            ...MasterDataActions::headerActions('sizes'),
        ])];
    }
}
