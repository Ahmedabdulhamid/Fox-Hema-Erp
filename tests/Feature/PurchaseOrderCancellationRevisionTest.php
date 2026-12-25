<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Database\Seeders\AccessManagementSeeder;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Purchasing\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderItem;
use App\Modules\Purchasing\Models\PurchaseReceipt;
use App\Modules\Purchasing\Models\PurchaseReceiptItem;
use App\Modules\Purchasing\Models\VendorBill;
use App\Modules\Purchasing\Services\PurchaseOrderService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\TestCase;

class PurchaseOrderCancellationRevisionTest extends TestCase
{
    use UsesIsolatedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessManagementSeeder::class);
        Module::where('code', 'purchasing')->update(['is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $actor = $this->provisionTestSuperAdmin();
        $actor->forceFill(['must_change_password' => false])->save();
        $this->actingAs($actor);
    }

    private function order(): PurchaseOrder
    {
        $order = PurchaseOrder::factory()->create(['created_by' => auth()->id()]);
        $product = Product::factory()->create(['category_id' => null]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
        PurchaseOrderItem::factory()->create(['purchase_order_id' => $order->id, 'variant_id' => $variant->id]);

        return $order->fresh();
    }

    public function test_unchanged_order_can_be_cancelled_from_the_actual_table_action(): void
    {
        $order = $this->order();
        $service = app(PurchaseOrderService::class);
        $page = Livewire::test(ListPurchaseOrders::class)->mountTableAction('cancel', $order);
        $tableRecord = $page->instance()->getTableRecord((string) $order->id);
        $this->assertArrayHasKey('has_active_receipts', $tableRecord->getAttributes());
        $this->assertSame($service->revision($order->fresh()), $page->get('mountedActions.0.data.revision'));
        $page->callMountedAction()->assertHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_category_correction_does_not_change_the_document_or_invalidate_the_open_action(): void
    {
        $order = $this->order();
        $page = Livewire::test(ListPurchaseOrders::class)->mountTableAction('cancel', $order);
        $header = $order->getRawOriginal();
        $lines = $order->items()->get()->map->getRawOriginal()->all();
        $order->items()->firstOrFail()->variant->product->update(['category_id' => Category::factory()->create()->id]);
        $this->assertSame($header, $order->fresh()->getRawOriginal());
        $this->assertSame($lines, $order->items()->get()->map->getRawOriginal()->all());
        $page->callMountedAction()->assertHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_open_modal_rejects_same_second_header_and_line_changes(): void
    {
        foreach (['header', 'line'] as $target) {
            $order = $this->order();
            $page = Livewire::test(ListPurchaseOrders::class)->mountTableAction('cancel', $order);
            $revision = $page->get('mountedActions.0.data.revision');
            if ($target === 'header') {
                DB::table('purchase_orders')->where('id', $order->id)->update(['notes' => 'Concurrent header edit']);
            } else {
                DB::table('purchase_order_items')->where('purchase_order_id', $order->id)->update(['notes' => 'Concurrent line edit']);
            }
            $this->assertSame($order->getRawOriginal('updated_at'), $order->fresh()->getRawOriginal('updated_at'));
            $page->callMountedAction()->assertHasErrors(['revision']);
            $this->assertSame($revision, $page->get('mountedActions.0.data.revision'));
            $this->assertSame('draft', $order->fresh()->status);
            $this->assertDatabaseCount('stock_movements', 0);
            $this->assertDatabaseCount('inventory_cost_entries', 0);
        }
    }

    public function test_attribute_order_and_query_only_attributes_do_not_change_revisions(): void
    {
        $order = $this->order();
        $service = app(PurchaseOrderService::class);
        $revision = $service->revision($order);
        $order->setRawAttributes(array_reverse($order->getAttributes(), true), true);
        $order->setAttribute('arbitrary_read_projection', 42);
        $this->assertSame($revision, $service->revision($order));
    }

    public function test_reordered_snapshot_json_objects_have_the_same_revision(): void
    {
        $order = $this->order();
        $item = $order->items()->firstOrFail();
        $item->update(['commercial_snapshot' => ['taxes' => [], 'discount' => ['amount' => '2', 'id' => 4]]]);
        $service = app(PurchaseOrderService::class);
        $revision = $service->revision($order);
        DB::table('purchase_order_items')->where('id', $item->id)->update([
            'commercial_snapshot' => json_encode(['discount' => ['id' => 4, 'amount' => '2'], 'taxes' => []], JSON_THROW_ON_ERROR),
        ]);
        $this->assertSame($revision, $service->revision($order));
    }

    public function test_line_insertions_and_deletions_invalidate_open_actions(): void
    {
        foreach (['insert', 'delete'] as $operation) {
            $order = $this->order();
            $page = Livewire::test(ListPurchaseOrders::class)->mountTableAction('cancel', $order);
            if ($operation === 'insert') {
                PurchaseOrderItem::factory()->create(['purchase_order_id' => $order->id]);
            } else {
                $order->items()->firstOrFail()->delete();
            }
            $page->callMountedAction()->assertHasErrors(['revision']);
            $this->assertSame('draft', $order->fresh()->status);
        }
    }

    public function test_cancelled_modal_can_be_reopened_without_a_false_conflict(): void
    {
        $order = $this->order();
        Livewire::test(ListPurchaseOrders::class)->mountTableAction('cancel', $order)->unmountTableAction()
            ->mountTableAction('cancel', $order)->callMountedAction()->assertHasNoErrors();
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_receipts_posted_movement_links_and_bills_block_cancellation_without_inventory_or_accounting_changes(): void
    {
        foreach (['receipt', 'posted_movement', 'vendor_bill'] as $restriction) {
            $order = $this->order();
            if ($restriction === 'vendor_bill') {
                VendorBill::factory()->create(['purchase_order_id' => $order->id, 'supplier_id' => $order->supplier_id]);
            } else {
                $receipt = PurchaseReceipt::factory()->create(['purchase_order_id' => $order->id, 'location_id' => $order->location_id]);
                if ($restriction === 'posted_movement') {
                    $line = $order->items()->firstOrFail();
                    $movement = StockMovement::create(['variant_id' => $line->variant_id, 'location_id' => $order->location_id,
                        'type' => 'purchase', 'quantity' => '1', 'unit_cost' => '5', 'created_by' => auth()->id()]);
                    PurchaseReceiptItem::factory()->create(['purchase_receipt_id' => $receipt->id, 'purchase_order_id' => $order->id,
                        'purchase_order_item_id' => $line->id, 'stock_movement_id' => $movement->id]);
                    DB::table('purchase_receipts')->where('id', $receipt->id)->update(['status' => 'cancelled']);
                }
            }
            $tables = ['stock_movements', 'stock_balances', 'inventory_cost_entries', 'inventory_cost_states', 'vendor_bills', 'treasury_entries'];
            $snapshot = fn (): array => collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
            $before = $snapshot();
            try {
                $service = app(PurchaseOrderService::class);
                $service->cancel(auth()->user(), $order, $service->revision($order));
                $this->fail('Cancellation accepted '.$restriction.'.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('status', $exception->errors());
            }
            $this->assertSame($before, $snapshot());
            $this->assertSame('draft', $order->fresh()->status);
        }
    }

    public function test_conflict_message_has_an_arabic_translation(): void
    {
        $message = 'This purchase order changed. Reload before continuing.';
        $this->assertNotSame($message, __($message, [], 'ar'));
        $this->assertSame($message, __($message, [], 'en'));
    }
}
