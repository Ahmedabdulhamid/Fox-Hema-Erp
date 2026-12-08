<?php

namespace App\Modules\Inventory\Filament\Resources\InventoryAdjustments\Pages;

use App\Modules\Inventory\Filament\InventoryFilterHost;
use App\Modules\Inventory\Filament\Resources\InventoryAdjustments\InventoryAdjustmentResource;
use Filament\Resources\Pages\ListRecords;

class ListInventoryAdjustments extends ListRecords implements InventoryFilterHost
{
    protected static string $resource = InventoryAdjustmentResource::class;

    /** @return array<string, mixed> */
    public function inventoryFilterState(): array
    {
        return $this->tableDeferredFilters ?? $this->tableFilters ?? [];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
