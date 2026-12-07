<?php

namespace App\Modules\Products\Filament\Resources\Brands\Pages;

use App\Filament\ActionMenu;
use App\Modules\MasterData\Filament\MasterDataActions;
use App\Modules\Products\Filament\Resources\Brands\BrandResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBrands extends ListRecords
{
    protected static string $resource = BrandResource::class;

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([
            CreateAction::make(),
            ...MasterDataActions::headerActions('brands'),
        ])];
    }
}
