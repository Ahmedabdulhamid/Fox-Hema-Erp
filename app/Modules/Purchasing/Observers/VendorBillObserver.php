<?php

namespace App\Modules\Purchasing\Observers;

use App\Modules\AccessManagement\Services\DocumentNumberService;
use App\Modules\Purchasing\Models\VendorBill;
use Illuminate\Support\Str;

class VendorBillObserver
{
    public function creating(VendorBill $bill): void
    {
        if (! filled($bill->uuid)) {
            $bill->uuid = (string) Str::uuid7();
        }

        app(DocumentNumberService::class)->allocateFinancial('BILL', $bill->uuid);
    }
}
