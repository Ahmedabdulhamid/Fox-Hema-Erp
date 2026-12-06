<?php

namespace App\Modules\Inventory\Filament\Resources\InventoryAdjustments\Pages;

use App\Modules\Inventory\Filament\Resources\InventoryAdjustments\InventoryAdjustmentResource;
use Filament\Resources\Pages\ListRecords;

class ListInventoryAdjustments extends ListRecords
{
    protected static string $resource = InventoryAdjustmentResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
