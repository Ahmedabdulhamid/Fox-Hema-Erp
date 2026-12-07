<?php

namespace App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\Pages;

use App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\StockReplenishmentRequestResource;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;

class ViewStockReplenishmentRequest extends ViewRecord
{
    protected static string $resource = StockReplenishmentRequestResource::class;

    protected function getHeaderActions(): array
    {
        $actions = StockReplenishmentRequestResource::workflowActions();

        if (count($actions) <= 1) {
            return $actions;
        }

        return [
            ActionGroup::make($actions)
                ->label(__('More actions'))
                ->button()
                ->icon('heroicon-m-ellipsis-vertical')
                ->color('gray')
                ->size('sm')
                ->tooltip(__('More actions'))
                ->dropdownPlacement('bottom-end'),
        ];
    }
}
