<?php

namespace App\Modules\Products\Filament\Resources\Categories\Pages;

use App\Modules\MasterData\Filament\MasterDataActions;
use App\Modules\Products\Filament\Resources\Categories\CategoryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCategories extends ListRecords
{
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            ...MasterDataActions::headerActions('categories'),
        ];
    }
}
