<?php

namespace App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\Pages;

use App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\StockReplenishmentRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListStockReplenishmentRequests extends ListRecords
{
    protected static string $resource = StockReplenishmentRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
