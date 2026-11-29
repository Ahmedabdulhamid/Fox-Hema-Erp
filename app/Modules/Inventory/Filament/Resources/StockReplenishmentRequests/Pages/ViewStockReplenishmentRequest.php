<?php

namespace App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\Pages;

use App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\StockReplenishmentRequestResource;
use Filament\Resources\Pages\ViewRecord;

class ViewStockReplenishmentRequest extends ViewRecord
{
    protected static string $resource = StockReplenishmentRequestResource::class;

    protected function getHeaderActions(): array
    {
        return StockReplenishmentRequestResource::workflowActions();
    }
}
