<?php

namespace Tests\Feature;

use App\Modules\Purchasing\Jobs\RunPurchaseOrderExport;
use App\Modules\Purchasing\Jobs\RunPurchaseOrderImport;
use App\Modules\Purchasing\Services\PurchaseOrderWorkbook;
use Tests\TestCase;

class PurchaseOrderExcelTest extends TestCase
{
    public function test_jobs_use_dedicated_safe_queues(): void
    {
        $import = new RunPurchaseOrderImport(1);
        $export = new RunPurchaseOrderExport(1);

        $this->assertSame('purchase_order_excel_database', $import->connection);
        $this->assertSame('purchase-order-imports', $import->queue);
        $this->assertSame('purchase_order_excel_database', $export->connection);
        $this->assertSame('purchase-order-exports', $export->queue);
        $this->assertSame([30, 60, 120, 300], $import->backoff());
        $this->assertGreaterThan($import->timeout, config('queue.connections.purchase_order_excel_database.retry_after'));
    }

    public function test_import_and_export_workbooks_are_intentionally_distinct(): void
    {
        $this->assertSame(['import_reference', 'supplier', 'receiving_location', 'order_date', 'expected_date', 'notes'], PurchaseOrderWorkbook::HEADERS);
        $this->assertSame(['import_reference', 'product', 'receiving_mode', 'product_variant', 'quantity', 'unit_price', 'discount', 'taxes', 'notes'], PurchaseOrderWorkbook::ITEMS);
        $this->assertSame('أوامر الشراء', PurchaseOrderWorkbook::SHEETS['ar']['orders']);
        $this->assertSame('Purchase Order Items', PurchaseOrderWorkbook::SHEETS['en']['items']);
    }
}
