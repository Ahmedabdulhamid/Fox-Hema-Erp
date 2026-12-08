<?php

namespace App\Modules\Purchasing\Filament\Resources\Suppliers\Pages;

use App\Filament\ActionMenu;
use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Purchasing\Filament\Resources\Suppliers\SupplierResource;
use App\Modules\Purchasing\Filament\Resources\VendorPayments\VendorPaymentResource;
use App\Modules\Purchasing\Filament\SupplierLifecycleActions;
use Filament\Actions\Action;
use Filament\Actions\EditAction;

class ViewSupplier extends ViewRecord
{
    protected static string $resource = SupplierResource::class;

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([
            EditAction::make(),
            Action::make('finance')->label(__('Supplier financial overview'))->visible(fn (): bool => VendorPaymentResource::canViewAny())
                ->url(fn (): string => SupplierResource::getUrl('finance', ['record' => $this->record])),
            ...SupplierLifecycleActions::rowActions(),
        ])];
    }
}
