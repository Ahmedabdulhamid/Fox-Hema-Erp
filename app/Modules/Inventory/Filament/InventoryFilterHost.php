<?php

namespace App\Modules\Inventory\Filament;

use Filament\Tables\Contracts\HasTable;

interface InventoryFilterHost extends HasTable
{
    /** @return array<string, mixed> */
    public function inventoryFilterState(): array;
}
