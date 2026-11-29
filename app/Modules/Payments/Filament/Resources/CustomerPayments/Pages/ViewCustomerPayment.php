<?php

namespace App\Modules\Payments\Filament\Resources\CustomerPayments\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Payments\Filament\Resources\CustomerPayments\CustomerPaymentResource;

class ViewCustomerPayment extends ViewRecord
{
    protected static string $resource = CustomerPaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
