<?php

namespace App\Modules\Sales\Filament\Resources\SalesReturns\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Sales\Filament\ReportsSalesValidationErrors;
use App\Modules\Sales\Filament\Resources\SalesReturns\SalesReturnResource;
use App\Modules\Sales\Filament\SalesReturnActions;
use Filament\Actions\EditAction;

class ViewSalesReturn extends ViewRecord
{
    use ReportsSalesValidationErrors;

    protected static string $resource = SalesReturnResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make(), SalesReturnActions::approve(), SalesReturnActions::post(), SalesReturnActions::cancel()];
    }
}
