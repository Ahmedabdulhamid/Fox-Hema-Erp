<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Database\Seeders\AccessManagementSeeder;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\LocationContext;
use App\Modules\InventoryCosting\Models\InventoryValuationSetting;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Purchasing\Filament\Resources\PurchaseReceipts\Pages\EditPurchaseReceipt;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchaseOrderService;
use App\Modules\Purchasing\Services\PurchaseReceiptService;
use Brick\Math\BigDecimal;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\PurchasingTestSetup;
use Tests\TestCase;

class PurchaseReceiptBulkEntryTest extends TestCase
{
    use PurchasingTestSetup;

    private User $actor;

    private Location $location;

    private Supplier $supplier;

    private Product $knownProduct;

    private Product $unknownProduct;

    private ProductVariant $smallVariant;

    private ProductVariant $mediumVariant;

    private Color $blackColor;

    private Color $whiteColor;

    private PurchaseOrderService $orders;

    private PurchaseReceiptService $receipts;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->setUpPurchasingDatabase();
        $this->seed(AccessManagementSeeder::class);
        Module::whereIn('code', ['purchasing', 'products', 'inventory', 'inventory_costing'])->update(['is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actor = $this->provisionTestSuperAdmin();
        $this->actor->forceFill(['must_change_password' => false])->save();
        $this->actingAs($this->actor);
        app(LocationContext::class)->setFor($this->actor, null);
        $this->location = Location::create(['name' => 'Bulk receipt warehouse', 'type' => 'warehouse', 'is_active' => true]);
        $this->supplier = Supplier::factory()->create();

        $category = Category::factory()->create();
        $this->knownProduct = Product::factory()->create([
            'category_id' => $category->id,
            'is_active' => true,
            'status' => 'active',
        ]);
        $this->unknownProduct = Product::factory()->create([
            'category_id' => $category->id,
            'is_active' => true,
            'status' => 'active',
        ]);
        $this->blackColor = Color::factory()->create(['name' => 'Black']);
        $this->whiteColor = Color::factory()->create(['name' => 'White']);
        Color::factory()->create(['name' => 'Catalog-only color']);
        $this->smallVariant = ProductVariant::factory()->create([
            'product_id' => $this->knownProduct->id,
            'color_id' => $this->blackColor->id,
            'size_id' => Size::factory()->create(['name' => 'S'])->id,
        ]);
        $this->mediumVariant = ProductVariant::factory()->create([
            'product_id' => $this->knownProduct->id,
            'color_id' => $this->whiteColor->id,
            'size_id' => Size::factory()->create(['name' => 'M'])->id,
        ]);
        InventoryValuationSetting::create(['category_id' => $category->id, 'costing_method' => 'fifo']);

        $this->orders = app(PurchaseOrderService::class);
        $this->receipts = app(PurchaseReceiptService::class);
    }

    public function test_bulk_receipt_values_are_capped_per_line_editable_and_saved_without_posting(): void
    {
        $order = $this->orders->create($this->actor, [
            'supplier_id' => $this->supplier->id,
            'location_id' => $this->location->id,
            'order_date' => today()->toDateString(),
            'items' => [
                [
                    'product_id' => $this->knownProduct->id,
                    'receiving_mode' => 'known',
                    'variant_id' => $this->smallVariant->id,
                    'quantity' => '30',
                    'unit_price' => '100',
                    'discount_amount' => '0',
                    'tax_amount' => '0',
                ],
                [
                    'product_id' => $this->knownProduct->id,
                    'receiving_mode' => 'known',
                    'variant_id' => $this->mediumVariant->id,
                    'quantity' => '4',
                    'unit_price' => '200',
                    'discount_amount' => '0',
                    'tax_amount' => '0',
                ],
                [
                    'product_id' => $this->unknownProduct->id,
                    'receiving_mode' => 'unknown',
                    'quantity' => '5',
                    'unit_price' => '300',
                    'discount_amount' => '0',
                    'tax_amount' => '0',
                ],
            ],
        ], (string) Str::uuid7());
        $order = $this->orders->confirm($this->actor, $order, $this->orders->revision($order));
        $firstReceipt = $order->receipts()->where('status', 'draft')->firstOrFail();
        $firstReceiptItems = $firstReceipt->items()->orderBy('id')->get();
        $partialItems = $firstReceiptItems->values()->map(fn ($item, $index): array => [
            'id' => $item->id,
            'quantity' => ['4', '2', '1'][$index],
            'unit_cost' => $item->unit_cost,
        ])->all();
        $firstReceipt = $this->receipts->update(
            $this->actor,
            $firstReceipt,
            ['items' => $partialItems],
            $this->receipts->revision($firstReceipt),
        );
        $this->receipts->post($this->actor, $firstReceipt, $this->receipts->revision($firstReceipt));

        $receipt = $order->receipts()->where('status', 'draft')->firstOrFail();
        $receiptItems = $receipt->items()->with('purchaseOrderItem.variant')->orderBy('id')->get();
        $receiptItemIds = $receiptItems->pluck('id')->all();
        $sourceLineIds = $receiptItems->pluck('purchase_order_item_id')->all();
        $this->assertCount(3, $receiptItems);
        $this->assertTrue($receiptItems[2]->purchaseOrderItem->variant->isUnallocated());

        $movementCount = DB::table('stock_movements')->count();
        $page = Livewire::test(EditPurchaseReceipt::class, ['record' => $receipt->uuid])
            ->assertSuccessful()
            ->assertSet('data.bulk_color_id', 'all')
            ->assertFormFieldExists('bulk_color_id', fn (Select $field): bool => array_keys($field->getOptions()) === [
                'all',
                $this->blackColor->id,
                $this->whiteColor->id,
            ]);

        $initialLines = $page->get('data.items');
        $initialQuantities = array_map('strval', array_values(array_column($initialLines, 'quantity')));
        $initialCosts = $this->normalizedCosts($initialLines);
        $page->set('data.receipt_product_id', (string) $this->knownProduct->id)
            ->set('data.receipt_color_ids', [$this->blackColor->id])
            ->set('data.receipt_variant_ids', [$this->smallVariant->id])
            ->set('data.bulk_color_id', (string) $this->blackColor->id)
            ->set('data.bulk_received_quantity', '20')
            ->set('data.bulk_unit_cost', '250')
            ->callAction(TestAction::make('applyBulkReceiptValues')->schemaComponent('receiptBulkActions'))
            ->assertHasNoFormErrors();
        $lines = $page->get('data.items');
        $expectedQuantities = $initialQuantities;
        $expectedQuantities[0] = '20';
        $this->assertSame($expectedQuantities, $this->normalizedQuantities($lines));
        $expectedCosts = $initialCosts;
        $expectedCosts[0] = '250.000000';
        $this->assertSame(
            $expectedCosts,
            $this->normalizedCosts($lines),
        );

        $page->set('data.bulk_received_quantity', '')
            ->set('data.bulk_unit_cost', '275')
            ->callAction(TestAction::make('applyBulkReceiptValues')->schemaComponent('receiptBulkActions'))
            ->assertHasNoFormErrors();
        $lines = $page->get('data.items');
        $expectedCosts[0] = '275.000000';
        $this->assertSame($expectedQuantities, $this->normalizedQuantities($lines));
        $this->assertSame($expectedCosts, $this->normalizedCosts($lines));

        $page->set('data.receipt_product_id', '')
            ->set('data.receipt_color_ids', [])
            ->set('data.receipt_variant_ids', [])
            ->set('data.bulk_color_id', 'all')
            ->set('data.bulk_received_quantity', '3')
            ->set('data.bulk_unit_cost', '')
            ->callAction(TestAction::make('applyBulkReceiptValues')->schemaComponent('receiptBulkActions'))
            ->assertHasNoFormErrors();
        $lines = $page->get('data.items');
        $this->assertSame(['3', '2', '3'], $this->normalizedQuantities($lines));
        $this->assertSame(['275.000000', '200.000000', '300.000000'], $this->normalizedCosts($lines));

        $lineKeys = array_keys($lines);
        $page->set("data.items.{$lineKeys[0]}.quantity", '1')
            ->set("data.items.{$lineKeys[0]}.unit_cost", '325');
        $page->call('save')->assertHasNoFormErrors();

        $receipt->refresh();
        $this->assertSame('draft', $receipt->status);
        $this->assertSame($receiptItemIds, $receipt->items()->orderBy('id')->pluck('id')->all());
        $this->assertSame($sourceLineIds, $receipt->items()->orderBy('id')->pluck('purchase_order_item_id')->all());
        $this->assertSame(['1.0000', '2.0000', '3.0000'], $receipt->items()->orderBy('id')->pluck('quantity')->all());
        $this->assertSame($movementCount, DB::table('stock_movements')->count());

        $reopened = Livewire::test(EditPurchaseReceipt::class, ['record' => $receipt->uuid])
            ->assertSuccessful();
        $lines = $reopened->get('data.items');
        $this->assertSame(['1', '2', '3'], $this->normalizedQuantities($lines));
        $this->assertSame(['325.000000', '200.000000', '300.000000'], $this->normalizedCosts($lines));
        $this->assertSame(['4', '2', '1'], array_column($lines, 'previously_received'));
        $this->assertSame(['26', '2', '4'], array_column($lines, 'remaining'));

        $this->assertSame($sourceLineIds, $receipt->fresh()->items()->orderBy('id')->pluck('purchase_order_item_id')->all());
        $this->assertSame($movementCount, DB::table('stock_movements')->count());
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, string>
     */
    private function normalizedCosts(array $lines): array
    {
        return array_values(array_map(fn (array $line): string => (string) BigDecimal::of($line['unit_cost'])->toScale(6), $lines));
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, string>
     */
    private function normalizedQuantities(array $lines): array
    {
        return array_map('strval', array_values(array_column($lines, 'quantity')));
    }
}
