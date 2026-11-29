<?php

namespace App\Modules\Purchasing\Filament\Resources\PurchaseReceipts\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Modules\Purchasing\Filament\Resources\PurchaseReceipts\PurchaseReceiptResource;
use App\Modules\Purchasing\Filament\Resources\PurchaseReceipts\Tables\PurchaseReceiptsTable;
use App\Modules\Purchasing\Filament\Resources\VendorBills\VendorBillResource;
use App\Modules\Purchasing\Models\VendorBill;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class ViewPurchaseReceipt extends ViewRecord
{
    protected static string $resource = PurchaseReceiptResource::class;

    protected function resolveRecord(int|string $key): Model
    {
        return parent::resolveRecord($key)->loadMissing('items.stockMovement.inventoryCostEntry');
    }

    protected function getHeaderActions(): array
    {
        return [EditAction::make(), ...PurchaseReceiptsTable::actions(),
            Action::make('createBill')->label(__('Create Bill'))
                ->visible(fn (): bool => $this->record->status === 'posted'
                    && Gate::allows('create', VendorBill::class))
                ->url(fn (): string => VendorBillResource::getUrl('create', ['receipt' => $this->record->uuid])),
        ];
    }
}
