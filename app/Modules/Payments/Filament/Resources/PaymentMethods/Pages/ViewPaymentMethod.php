<?php

namespace App\Modules\Payments\Filament\Resources\PaymentMethods\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Payments\Filament\Resources\PaymentMethods\PaymentMethodResource;
use Filament\Actions\EditAction;

class ViewPaymentMethod extends ViewRecord
{
    protected static string $resource = PaymentMethodResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()->label(__('payment_methods.actions.edit')), PaymentMethodResource::statusAction(true), PaymentMethodResource::statusAction(false)];
    }
}
