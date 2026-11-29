<?php

namespace App\Modules\Purchasing\Jobs;

use App\Modules\Purchasing\Services\PurchaseOrderExcelManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RunPurchaseOrderImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public function __construct(public int $operationId)
    {
        $this->onConnection('purchase_order_excel_database');
        $this->onQueue('purchase-order-imports');
    }

    public function backoff(): array
    {
        return config('purchase-order-excel.backoff');
    }

    public function handle(PurchaseOrderExcelManager $manager): void
    {
        $manager->runImport($this->operationId);
    }

    public function failed(?Throwable $exception): void
    {
        app(PurchaseOrderExcelManager::class)->failOperation($this->operationId);
    }
}
