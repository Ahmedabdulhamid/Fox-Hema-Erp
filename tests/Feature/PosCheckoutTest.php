<?php

namespace Tests\Feature;

use App\Http\Middleware\BindPosOfflineContext;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\Role;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\DocumentNumberService;
use App\Modules\AccessManagement\Services\LocationContext;
use App\Modules\AccessManagement\Services\ModuleRegistry;
use App\Modules\AccessManagement\Services\RequestAuthorizationFacts;
use App\Modules\Discounts\Models\Discount;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\StockReplenishmentWorkflow;
use App\Modules\InventoryCosting\Models\InventoryValuationSetting;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Payments\Services\CustomerAccounts;
use App\Modules\Payments\Services\PaymentsPermissions;
use App\Modules\POS\Data\PosReturnContext;
use App\Modules\POS\Filament\Pages\PosReturns;
use App\Modules\POS\Filament\Pages\PosTerminal;
use App\Modules\POS\Filament\Resources\PosSessions\Pages\ListPosSessions;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Models\PosTransaction;
use App\Modules\POS\Models\StockReplenishmentRequest;
use App\Modules\POS\Services\LocalOfflineSaleRecovery;
use App\Modules\POS\Services\PosAccess;
use App\Modules\POS\Services\PosCheckoutService;
use App\Modules\POS\Services\PosDeviceManagement;
use App\Modules\POS\Services\PosInvoiceSearch;
use App\Modules\POS\Services\PosOfflineAuthorizationLease;
use App\Modules\POS\Services\PosOfflineOutboxes;
use App\Modules\POS\Services\PosOfflineReturnSources;
use App\Modules\POS\Services\PosOfflineReturnSyncService;
use App\Modules\POS\Services\PosOfflineSaleSyncService;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\POS\Services\PosSalesReturnService;
use App\Modules\POS\Services\PosShiftService;
use App\Modules\POS\Services\PosTerminalCatalog;
use App\Modules\POS\Services\StockReplenishmentRequests;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\ProductLifecycleManager;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchaseOrderCalculator;
use App\Modules\Purchasing\Services\PurchaseOrderProductSelection;
use App\Modules\Purchasing\Services\PurchaseOrderService;
use App\Modules\Purchasing\Services\PurchaseReceiptService;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Services\SalesLinePricing;
use App\Modules\Sales\Services\SalesPermissions;
use App\Modules\Sales\Services\SalesReturnApprovalService;
use App\Modules\Sales\Services\SalesReturnService;
use App\Modules\Treasury\Models\TreasuryAccount;
use App\Modules\Treasury\Models\TreasuryEntry;
use App\Modules\Treasury\Services\TreasuryPermissions;
use App\Modules\Treasury\Services\TreasuryService;
use Brick\Math\BigDecimal;
use Closure;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\HasConfiguredSalesPricing;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class PosCheckoutTest extends TestCase
{
    use HasConfiguredSalesPricing;
    use RefreshDatabase;

    private User $actor;

    private Location $branch;

    private ProductVariant $variant;

    private TreasuryAccount $cash;

    private PaymentMethod $method;

    private PosSession $shift;

    protected function setUp(): void
    {
        parent::setUp();
        /** Initial schema creation can resolve numbering before its registry table exists. */
        $this->app->forgetInstance(DocumentNumberService::class);
        app(ModuleRegistry::class)->register();
        Module::whereIn('code', ['pos', 'payments', 'sales', 'treasury', 'inventory', 'inventory_costing', 'products', 'purchasing', 'taxes', 'discounts'])
            ->update(['is_active' => true]);
        $this->branch = Location::create(['name' => 'Checkout branch', 'type' => 'branch', 'is_active' => true]);
        $this->actor = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $this->actor->locations()->attach($this->branch);
        setPermissionsTeamId($this->branch->id);
        $this->actor->givePermissionTo([...PosPermissions::all(), ...PaymentsPermissions::all(),
            ...TreasuryPermissions::all(), ...SalesPermissions::all(), ...InventoryPermissions::all(), ...PurchasingPermissions::all()]);
        $this->actingAs($this->actor);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $category = Category::factory()->create();
        $product = Product::factory()->create(['category_id' => $category->id, 'status' => 'active',
            'is_active' => true, 'has_fixed_selling_price' => true, 'sale_price' => '100']);
        $this->variant = ProductVariant::factory()->create(['product_id' => $product->id, 'is_active' => true]);
        InventoryValuationSetting::create(['category_id' => $category->id, 'costing_method' => 'fifo']);
        $orders = app(PurchaseOrderService::class);
        $order = $orders->create($this->actor, [
            'supplier_id' => Supplier::factory()->create()->id, 'location_id' => $this->branch->id,
            'order_date' => today()->toDateString(), 'items' => [[
                'product_id' => $product->id, 'variant_id' => $this->variant->id,
                'receiving_mode' => app(PurchaseOrderProductSelection::class)->formState($this->variant)['receiving_mode'],
                'quantity' => '10', 'unit_price' => '20',
            ]],
        ], (string) Str::uuid7());
        $order = $orders->confirm($this->actor, $order, $orders->revision($order));
        $receipts = app(PurchaseReceiptService::class);
        $receipt = $order->receipts()->firstOrFail();
        $receipt = $receipts->update($this->actor, $receipt, ['items' => [[
            'id' => $receipt->items()->firstOrFail()->id, 'quantity' => '10', 'unit_cost' => '20',
        ]]], $receipts->revision($receipt));
        $receipts->post($this->actor, $receipt, $receipts->revision($receipt));

        $this->cash = TreasuryAccount::factory()->create(['location_id' => $this->branch->id, 'created_by' => $this->actor->id]);
        $this->method = PaymentMethod::factory()->create(['type' => 'cash', 'requires_reference' => false, 'available_in_pos' => true]);
        $devices = app(PosDeviceManagement::class);
        $device = $devices->register($this->actor, ['name' => 'Checkout register', 'location_id' => $this->branch->id]);
        $devices->configurePaymentMethod($this->actor, $device, (int) $this->method->id, (int) $this->cash->id);
        $this->shift = app(PosShiftService::class)->open($this->actor, (int) $device->id, (int) $this->cash->id, '0', (string) Str::uuid7());
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return ['items' => [['variant_id' => $this->variant->id, 'quantity' => '1', 'discount_id' => null]],
            'tenders' => [['payment_method_id' => $this->method->id, 'amount' => '100']], 'cash_received' => '120'];
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        return collect(['pos_transactions', 'sales_orders', 'sales_deliveries', 'sales_invoices', 'sales_stock_reservations',
            'payments', 'payment_allocations', 'treasury_operations', 'treasury_entries', 'stock_balances',
            'stock_movements', 'inventory_cost_states', 'inventory_cost_entries', 'fifo_layers', 'fifo_layer_consumptions'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
    }

    public function test_checkout_delivers_invoices_settles_and_replays_once_after_closing(): void
    {
        $service = app(PosCheckoutService::class);
        $key = (string) Str::uuid7();
        $transaction = $service->checkout($this->actor, (int) $this->shift->id, $key, $this->payload());
        $this->assertSame('completed', $transaction->sync_status);
        $this->assertSame('20.0000', $transaction->result_payload['cash_change']);
        $this->assertSame('pos', $transaction->salesOrder->channel);
        $this->assertSame('posted', $transaction->salesInvoice->status);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $this->assertDatabaseHas('sales_deliveries', ['sales_order_id' => $transaction->sales_order_id, 'status' => 'posted']);
        $balance = StockBalance::where('variant_id', $this->variant->id)->where('location_id', $this->branch->id)->firstOrFail();
        $this->assertSame('9.0000', $balance->quantity_on_hand);
        $this->assertSame('0.0000', $balance->quantity_reserved);
        $this->assertSame('100.0000', app(TreasuryService::class)->balance($this->actor, $this->cash));
        $beforeReplay = $this->snapshot();
        $this->assertSame($transaction->id, $service->checkout($this->actor, (int) $this->shift->id, $key, $this->payload())->id);
        $this->assertSame($beforeReplay, $this->snapshot());

        app(PosShiftService::class)->close($this->actor, (int) $this->shift->id, [
            'counted_cash' => '100', 'tender_counts' => [$this->method->id => '100'],
        ], (string) Str::uuid7());
        $this->assertSame($transaction->id, $service->checkout($this->actor, (int) $this->shift->id, $key, $this->payload())->id);
        $conflicting = $this->payload();
        $conflicting['cash_received'] = '150';
        try {
            $service->checkout($this->actor, (int) $this->shift->id, $key, $conflicting);
            $this->fail('Conflicting replay accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('client_transaction_id', $exception->errors());
        }
        $this->assertSame($beforeReplay, $this->snapshot());
    }

    public function test_recent_history_uses_invoice_snapshots_and_batched_relationship_queries(): void
    {
        $this->variant->product()->update(['name' => 'Historical POS product']);
        $this->variant->update(['sku' => 'HISTORY-SKU']);

        $checkout = app(PosCheckoutService::class);
        $firstTransaction = $checkout->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $firstInvoiceItem = $firstTransaction->salesInvoice->items()->firstOrFail();
        $productNameAtSale = $firstInvoiceItem->commercial_snapshot['product_name'];
        $skuAtSale = $firstInvoiceItem->commercial_snapshot['sku'];

        $this->variant->product()->update(['name' => 'Changed catalog product']);
        $this->variant->update(['sku' => 'CURRENT-SKU']);

        $terminal = new PosTerminal;
        $terminal->locationId = (int) $this->branch->id;
        $queryCount = 0;
        DB::listen(function (QueryExecuted $query) use (&$queryCount): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                $queryCount++;
            }
        });

        $oneInvoiceHistory = $terminal->recentTransactions();
        $oneInvoiceQueryCount = $queryCount;
        $this->assertCount(1, $oneInvoiceHistory);
        $firstInvoiceHistory = collect($oneInvoiceHistory)->firstWhere('invoice_number', $firstTransaction->salesInvoice->invoice_number);
        $this->assertNotNull($firstInvoiceHistory);
        $this->assertSame($productNameAtSale, $firstInvoiceHistory['items'][0]['product_name']);
        $this->assertSame($skuAtSale, $firstInvoiceHistory['items'][0]['sku']);

        for ($sale = 0; $sale < 2; $sale++) {
            $checkout->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        }

        $queryCount = 0;
        $severalInvoicesHistory = $terminal->recentTransactions();
        $severalInvoicesQueryCount = $queryCount;

        $this->assertCount(3, $severalInvoicesHistory);
        $this->assertLessThanOrEqual(
            $oneInvoiceQueryCount + 1,
            $severalInvoicesQueryCount,
            "History query count grew from {$oneInvoiceQueryCount} to {$severalInvoicesQueryCount} for three invoices.",
        );
    }

    public function test_invoice_search_returns_server_paginated_authorized_invoice_and_product_details(): void
    {
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $this->payload(),
        );
        $invoice = $sale->salesInvoice;
        $search = app(PosInvoiceSearch::class);

        foreach ([$invoice->invoice_number, substr($invoice->invoice_number, -3)] as $term) {
            $results = $search->search($this->actor, ['search' => $term]);

            $this->assertSame(10, $results->perPage());
            $this->assertSame(1, $results->total());
            $record = $results->items()[0];
            $this->assertSame($invoice->invoice_number, $record['invoice_number']);
            $this->assertSame($sale->uuid, $record['pos_transaction_uuid']);
            $this->assertSame($this->branch->name, $record['branch']);
            $this->assertSame($this->actor->name, $record['cashier']);
            $this->assertSame($this->method->name, $record['payment_methods'][0]);
            $this->assertSame($this->variant->product->name, $record['items'][0]['product_name']);
            $this->assertSame('1.0000', $record['items'][0]['remaining_quantity']);
            $this->assertTrue($record['can_return']);
        }

        $unauthorizedBranch = Location::create(['name' => 'Unassigned branch', 'type' => 'branch', 'is_active' => true]);
        try {
            $search->search($this->actor, ['location_id' => (int) $unauthorizedBranch->id]);
            $this->fail('Invoice search allowed an unauthorized branch.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_offline_sale_sync_posts_once_and_retries_without_duplicate_financial_or_inventory_records(): void
    {
        $scope = [
            'branch_id' => (int) $this->branch->id,
            'device_id' => (int) $this->shift->pos_device_id,
            'session_id' => (int) $this->shift->id,
            'cashier_id' => (int) $this->actor->id,
        ];
        $cart = [$this->variant->id => ['quantity' => '1', 'discount_id' => null]];
        $envelope = [
            'client_transaction_id' => (string) Str::uuid7(),
            'outbox_id' => (string) Str::uuid7(),
            'scope' => $scope,
            'sale' => $this->payload(),
            'quote' => app(PosTerminalCatalog::class)->quote($this->actor, (int) $this->branch->id, $cart),
        ];
        $sync = app(PosOfflineSaleSyncService::class);
        app(PosOfflineOutboxes::class)->register($this->actor, $this->shift->posDevice, $scope, $envelope['outbox_id']);
        $envelope['quote']['items'] = array_values(array_map(fn (array $item): array => array_intersect_key($item, array_flip([
            'variant_id', 'quantity', 'discount_id', 'unit_price', 'subtotal', 'discount_amount', 'tax_amount', 'line_total',
        ])), $envelope['quote']['items']));
        $envelope['quote'] = array_intersect_key($envelope['quote'], array_flip([
            'items', 'subtotal', 'discount_amount', 'tax_amount', 'total_amount',
        ]));
        $envelope['quote'] = array_intersect_key($envelope['quote'], array_flip([
            'items', 'subtotal', 'discount_amount', 'tax_amount', 'total_amount',
        ]));
        $envelope['quote'] = array_intersect_key($envelope['quote'], array_flip([
            'items', 'subtotal', 'discount_amount', 'tax_amount', 'total_amount',
        ]));
        $beforeSync = $this->snapshot();
        foreach (['0.001', '0.0002', '1.5', '2.25', '1.00001', '0', '-1'] as $quantity) {
            foreach (['sale', 'quote'] as $boundary) {
                $invalid = $envelope;
                $invalid[$boundary]['items'][0]['quantity'] = $quantity;
                try {
                    $sync->synchronize($this->actor, $this->shift->posDevice, $invalid);
                    $this->fail('A non-whole POS sale quantity was accepted.');
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey($boundary.'.items.0.quantity', $exception->errors());
                }
            }
            $payload = $this->payload();
            $payload['items'][0]['quantity'] = $quantity;
            try {
                app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $payload);
                $this->fail('A non-whole online checkout quantity was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('items.0.quantity', $exception->errors());
            }
            try {
                app(PosTerminalCatalog::class)->quote($this->actor, (int) $this->branch->id, [$this->variant->id => ['quantity' => $quantity]]);
                $this->fail('A non-whole POS cart quantity was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('cart.'.$this->variant->id.'.quantity', $exception->errors());
            }
        }
        $this->assertSame($beforeSync, $this->snapshot());

        $first = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);
        $beforeRetry = $this->snapshot();
        $retry = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);

        $this->assertSame('completed', $first['status']);
        $this->assertNotSame($beforeSync, $beforeRetry);
        $this->assertSame($first['transaction_uuid'], $retry['transaction_uuid']);
        $this->assertSame($first['result'], $retry['result']);
        $this->assertSame($beforeRetry, $this->snapshot());
        $this->assertDatabaseCount('pos_transactions', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame(
            DB::table('stock_movements')->count() - count(json_decode($beforeSync['stock_movements'], true, flags: JSON_THROW_ON_ERROR)),
            1,
        );
    }

    public function test_registered_offline_sale_with_archived_item_is_preserved_for_authorized_review(): void
    {
        $this->actor->givePermissionTo(['products.view', 'products.variants.update']);
        $scope = [
            'branch_id' => (int) $this->branch->id,
            'device_id' => (int) $this->shift->pos_device_id,
            'session_id' => (int) $this->shift->id,
            'cashier_id' => (int) $this->actor->id,
        ];
        $outboxId = (string) Str::uuid7();
        $clientOccurredAt = null;
        $envelope = null;

        Carbon::setTestNow('2026-12-01 10:00:00');
        try {
            app(PosOfflineOutboxes::class)->register($this->actor, $this->shift->posDevice, $scope, $outboxId);
            $clientOccurredAt = now()->addSecond()->toIso8601String();
            $envelope = [
                'client_transaction_id' => (string) Str::uuid7(),
                'outbox_id' => $outboxId,
                'client_occurred_at' => $clientOccurredAt,
                'scope' => $scope,
                'sale' => $this->payload(),
                'quote' => app(PosTerminalCatalog::class)->quote(
                    $this->actor,
                    (int) $this->branch->id,
                    [$this->variant->id => ['quantity' => '1', 'discount_id' => null]],
                ),
            ];
            $envelope['quote']['items'] = array_map(fn (array $item): array => array_intersect_key($item, array_flip([
                'variant_id', 'quantity', 'discount_id', 'unit_price', 'subtotal', 'discount_amount', 'tax_amount', 'line_total',
            ])), $envelope['quote']['items']);

            $envelope['quote'] = array_intersect_key($envelope['quote'], array_flip([
                'items', 'subtotal', 'discount_amount', 'tax_amount', 'total_amount',
            ]));

            $catalogBeforeArchive = app(PosTerminalCatalog::class)->offlineCatalogPage($this->actor, (int) $this->branch->id, 1);
            $this->assertCount(1, $catalogBeforeArchive['items']);
            Carbon::setTestNow('2026-12-01 10:00:05');
            app(ProductLifecycleManager::class)->archiveVariant($this->actor, $this->variant);
            $catalog = app(PosTerminalCatalog::class)->offlineCatalogPage($this->actor, (int) $this->branch->id, 1);
            $this->assertSame([], $catalog['items']);
            $archivedVariant = $this->variant->fresh();
            $this->assertTrue($archivedVariant->updated_at->greaterThan(Carbon::parse($clientOccurredAt)));
            $this->assertTrue($archivedVariant->product->updated_at->greaterThan(Carbon::parse($clientOccurredAt)));
            $this->assertSame('10.0000', StockBalance::query()
                ->where('variant_id', $this->variant->id)
                ->where('location_id', $this->branch->id)
                ->firstOrFail()->quantity_available);
            $before = $this->snapshot();
            try {
                app(PosOfflineSaleSyncService::class)->synchronize($this->actor, $this->shift->posDevice, $envelope);
                $this->fail('An archived variant must not be posted from client-controlled timestamps.');
            } catch (ValidationException $exception) {
                $this->assertSame(
                    [__('pos.validation.variant_unavailable')],
                    $exception->errors()['cart.'.$this->variant->id.'.quantity'],
                );
            }

            $this->assertSame($before, $this->snapshot());
            $this->assertDatabaseHas('stock_balances', [
                'variant_id' => $this->variant->id,
                'location_id' => $this->branch->id,
                'quantity_on_hand' => '10.0000',
            ]);
            $this->assertDatabaseCount('pos_transactions', 0);
            $this->assertFalse($this->variant->fresh()->is_active);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_existing_and_current_offline_payloads_sync_and_retry_without_duplicates(): void
    {
        $existingSale = $this->registeredOfflineSale();
        $sale = $this->registeredOfflineSale();
        unset($existingSale['sale']['manual_discount_type'], $existingSale['sale']['manual_discount_value']);
        $sale['sale']['manual_discount_type'] = 'fixed';
        $sale['sale']['manual_discount_value'] = '10';
        $quote = app(PosTerminalCatalog::class)->quote(
            $this->actor,
            (int) $this->branch->id,
            [$this->variant->id => ['quantity' => '1', 'discount_id' => null]],
            'fixed',
            '10',
        );
        $quote['items'] = array_values(array_map(fn (array $item): array => array_intersect_key($item, array_flip([
            'variant_id', 'quantity', 'discount_id', 'unit_price', 'subtotal', 'discount_amount', 'tax_amount',
            'line_total', 'manual_discount_amount',
        ])), $quote['items']));
        $sale['quote'] = $quote;
        $sale['sale']['tenders'][0]['amount'] = $quote['total_amount'];
        $sale['sale']['cash_received'] = $quote['total_amount'];

        app(LocationContext::class)->setFor($this->actor, (int) $this->branch->id);
        $syncUrl = route('pos.offline.sync', ['device' => $this->shift->pos_device_id]);
        $invalidSale = $existingSale;
        $invalidSale['sale']['unexpected'] = 'not-allowed';
        $invalidSale['quote']['items'][0]['unexpected'] = 'not-allowed';
        $beforeInvalidSync = $this->snapshot();
        $invalidResponse = $this->postJson($syncUrl, $invalidSale)->assertUnprocessable();
        $this->assertSame(
            ['يجب أن يكون تفاصيل البيع قائمة.'],
            $invalidResponse->json('errors.sale'),
        );
        $this->assertSame(
            ['يجب أن يكون الصنف المسعّر قائمة.'],
            $invalidResponse->json('errors')['quote.items.0'],
        );
        $this->assertSame($beforeInvalidSync, $this->snapshot());

        $existingFirst = $this->postJson($syncUrl, $existingSale)->assertOk()->json();
        $existingPosted = $this->snapshot();
        $existingRetry = $this->postJson($syncUrl, $existingSale)->assertOk()->json();

        $this->assertSame('completed', $existingFirst['status']);
        $this->assertSame($existingFirst['transaction_uuid'], $existingRetry['transaction_uuid']);
        $this->assertSame($existingPosted, $this->snapshot());

        $first = $this->postJson($syncUrl, $sale)->assertOk()->json();
        $posted = $this->snapshot();
        $retry = $this->postJson($syncUrl, $sale)->assertOk()->json();

        $this->assertSame('completed', $first['status']);
        $this->assertSame($first['transaction_uuid'], $retry['transaction_uuid']);
        $this->assertSame($first['result'], $retry['result']);
        $this->assertSame($posted, $this->snapshot());
        $this->assertDatabaseCount('pos_transactions', 2);
        $this->assertDatabaseCount('sales_invoices', 2);
        $this->assertDatabaseCount('payments', 2);
        $this->assertSame('90.0000', PosTransaction::where('client_transaction_id', $sale['client_transaction_id'])
            ->firstOrFail()->salesInvoice->total_amount);
    }

    public function test_legacy_registered_offline_sale_without_quote_still_synchronizes(): void
    {
        $sale = $this->registeredOfflineSale();
        unset($sale['quote']);

        $result = app(PosOfflineSaleSyncService::class)->synchronize($this->actor, $this->shift->posDevice, $sale);

        $this->assertSame('completed', $result['status']);
        $this->assertDatabaseCount('pos_transactions', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertSame('9.0000', StockBalance::query()
            ->where('variant_id', $this->variant->id)
            ->where('location_id', $this->branch->id)
            ->firstOrFail()->quantity_on_hand);
    }

    #[TestWith(['active'])]
    #[TestWith(['expired'])]
    #[TestWith(['disabled'])]
    #[TestWith(['unassigned'])]
    #[TestWith(['missing'])]
    #[TestWith(['changed_value'])]
    public function test_offline_discount_sync_preserves_saved_sale_and_requires_current_eligibility(string $state): void
    {
        $this->variant->product()->update(['sale_price' => '299']);
        $discount = Discount::factory()->create(['value' => '15', 'usage' => 'sales']);
        $this->variant->product->discounts()->attach($discount);
        $sale = $this->registeredOfflineSale();
        $sale['sale']['items'][0]['discount_id'] = (string) $discount->id;
        $quote = app(PosTerminalCatalog::class)->quote($this->actor, (int) $this->branch->id,
            [$this->variant->id => ['quantity' => '1', 'discount_id' => $discount->id]]);
        $sale['quote']['items'] = array_values(array_map(fn (array $item): array => array_intersect_key($item, array_flip([
            'variant_id', 'quantity', 'discount_id', 'unit_price', 'subtotal', 'discount_amount', 'tax_amount', 'line_total',
        ])), $quote['items']));
        foreach (['subtotal', 'discount_amount', 'tax_amount', 'total_amount'] as $field) {
            $sale['quote'][$field] = $quote[$field];
        }
        $sale['sale']['tenders'][0]['amount'] = $sale['sale']['cash_received'] = '254.1500';
        $this->assertSame('254.1500', $quote['total_amount']);
        $catalog = app(PosTerminalCatalog::class)->offlineCatalogPage($this->actor, (int) $this->branch->id, 1);
        $product = collect($catalog['items'])->firstWhere('id', $this->variant->product_id);
        $this->assertSame((int) $discount->id, $product['discounts'][0]['id']);
        $saved = json_encode($sale, JSON_THROW_ON_ERROR);

        if ($state === 'expired') {
            $discount->update(['ends_at' => now()->subSecond()]);
        } elseif ($state === 'disabled') {
            $discount->update(['is_active' => false]);
        } elseif ($state === 'unassigned') {
            $this->variant->product->discounts()->detach($discount);
        } elseif ($state === 'missing') {
            $discount->delete();
        } elseif ($state === 'changed_value') {
            $discount->update(['value' => '10']);
        }
        $before = $this->snapshot();
        $sync = app(PosOfflineSaleSyncService::class);
        if ($state !== 'active') {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $sync->synchronize($this->actor, $this->shift->posDevice, $sale);
                    $this->fail('An invalid or changed discount must not post the saved sale.');
                } catch (ValidationException $exception) {
                    $field = $state === 'changed_value' ? 'cart' : 'cart.'.$this->variant->id.'.discount_id';
                    $this->assertArrayHasKey($field, $exception->errors());
                    if ($state !== 'changed_value') {
                        $this->assertSame([__('pos.validation.invalid_discount')], $exception->errors()[$field]);
                    }
                }
                $this->assertSame($before, $this->snapshot());
                $this->assertSame($saved, json_encode($sale, JSON_THROW_ON_ERROR));
            }
            $this->assertNull(DB::table('pos_offline_outboxes')->where('uuid', $sale['outbox_id'])->value('sealed_at'));
            $this->assertSame($before, $this->snapshot());

            return;
        }
        $first = $sync->synchronize($this->actor, $this->shift->posDevice, $sale);
        $this->assertSame('completed', $first['status']);
        $transaction = PosTransaction::where('client_transaction_id', $sale['client_transaction_id'])->firstOrFail();
        $this->assertSame('254.1500', $transaction->salesInvoice->total_amount);
        $discount->update(['is_active' => false]);
        $posted = $this->snapshot();
        $this->assertSame($first, $sync->synchronize($this->actor, $this->shift->posDevice, $sale));
        $this->assertSame($posted, $this->snapshot());
        $this->assertSame($saved, json_encode($sale, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function registeredOfflineSale(): array
    {
        $scope = ['branch_id' => (int) $this->branch->id, 'device_id' => (int) $this->shift->pos_device_id,
            'session_id' => (int) $this->shift->id, 'cashier_id' => (int) $this->actor->id];
        $outboxId = (string) Str::uuid7();
        app(PosOfflineOutboxes::class)->register($this->actor, $this->shift->posDevice, $scope, $outboxId);
        $quote = app(PosTerminalCatalog::class)->quote($this->actor, (int) $this->branch->id,
            [$this->variant->id => ['quantity' => '1', 'discount_id' => null]]);
        $quote['items'] = array_values(array_map(fn (array $item): array => array_intersect_key($item, array_flip([
            'variant_id', 'quantity', 'discount_id', 'unit_price', 'subtotal', 'discount_amount', 'tax_amount',
            'line_total', 'manual_discount_amount',
        ])), $quote['items']));
        $salePayload = $this->payload();
        $salePayload['manual_discount_type'] = null;
        $salePayload['manual_discount_value'] = '0.0000';

        return ['client_transaction_id' => (string) Str::uuid7(), 'outbox_id' => $outboxId,
            'scope' => $scope, 'sale' => $salePayload, 'quote' => $quote];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_local_test_cancellation_preserves_evidence_replay_finances_and_manifest(bool $firstSaleExists): void
    {
        $sale = $this->registeredOfflineSale();
        DB::table('pos_offline_outboxes')->where('uuid', $sale['outbox_id'])->update(['uuid' => LocalOfflineSaleRecovery::OUTBOX]);
        $sale['outbox_id'] = LocalOfflineSaleRecovery::OUTBOX;
        $sync = app(PosOfflineSaleSyncService::class);
        $records = [];
        foreach ([LocalOfflineSaleRecovery::MANIFEST[0], LocalOfflineSaleRecovery::MANIFEST[2]] as $id) {
            $completed = $sale;
            $completed['client_transaction_id'] = $id;
            if ($id !== LocalOfflineSaleRecovery::MANIFEST[0] || $firstSaleExists) {
                $sync->synchronize($this->actor, $this->shift->posDevice, $completed);
            }
            $completed['status'] = 'completed';
            $completed['scopeKey'] = implode(':', $sale['scope']);
            if ($id === LocalOfflineSaleRecovery::MANIFEST[0]) {
                unset($completed['outbox_id']);
                $completed['created_at'] = '2026-11-08T19:44:34.278Z';
                $completed['synced_at'] = '2026-11-08T19:45:29.598Z';
                $completed['result'] = ['sales_order_id' => 999990, 'sales_invoice_id' => 999990,
                    'sales_invoice_uuid' => (string) Str::uuid7(), 'invoice_number' => 'HISTORICAL-ACK'];
            }
            $records[] = $completed;
        }
        $rejected = $sale;
        $rejected['client_transaction_id'] = LocalOfflineSaleRecovery::SALE;
        $rejected['status'] = 'conflict';
        $rejected['scopeKey'] = implode(':', $sale['scope']);
        $rejected['created_at'] = '2026-11-08T19:45:15.697Z';
        $rejected['original_sale'] = $sale['sale'];
        $rejected['original_sale']['cash_received'] = '54.1500';
        $rejected['error_history'] = [['status' => 422, 'message' => 'Unavailable discount']];
        unset($rejected['outbox_id']);
        $records[] = $rejected;
        $evidence = ['scope' => $sale['scope'], 'outbox' => ['id' => LocalOfflineSaleRecovery::OUTBOX,
            'registered' => true, 'frozen' => true, 'sealed' => false, 'transaction_ids' => LocalOfflineSaleRecovery::MANIFEST],
            'transactions' => $records];
        $recovery = app(LocalOfflineSaleRecovery::class);
        $reason = 'Explicitly approved cancellation of the disposable local test sale.';
        $before = $this->snapshot();
        $this->assertNull($recovery->cancel($this->actor, $evidence, $reason));
        $this->assertSame($before, $this->snapshot());
        $unprivileged = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        try {
            $recovery->cancel($unprivileged, $evidence, $reason, true);
            $this->fail('Unprivileged cancellation must be refused.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $cancelled = $recovery->cancel($this->actor, $evidence, $reason, true);
        $this->assertTrue($recovery->isTerminal($cancelled, LocalOfflineSaleRecovery::OUTBOX));
        $this->assertSame($evidence, $cancelled->request_payload['evidence']);
        $this->assertSame('rejected', $cancelled->sync_status);
        $this->assertNull($cancelled->sales_invoice_id);
        $after = $this->snapshot();
        $this->assertSame(array_diff_key($before, ['pos_transactions' => true]), array_diff_key($after, ['pos_transactions' => true]));
        $this->assertSame($cancelled->id, $recovery->cancel($this->actor, $evidence, $reason, true)->id);
        $this->assertSame($after, $this->snapshot());
        $ack = $sync->synchronize($this->actor, $this->shift->posDevice, [
            'scope' => $sale['scope'], 'outbox_id' => LocalOfflineSaleRecovery::OUTBOX,
            'client_transaction_id' => LocalOfflineSaleRecovery::SALE, 'sale' => $sale['sale'], 'quote' => $sale['quote'],
        ]);
        $this->assertSame('cancelled', $ack['status']);
        $competing = new \PDO('mysql:host='.DB::connection()->getConfig('host').';port='.DB::connection()->getConfig('port')
            .';dbname='.DB::connection()->getDatabaseName(), DB::connection()->getConfig('username'), DB::connection()->getConfig('password'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 3]);
        $competing->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $competing->exec("UPDATE pos_offline_outboxes SET transaction_ids = '[]' WHERE uuid = '".LocalOfflineSaleRecovery::OUTBOX."'");
            $this->fail('A competing connection must not change an uncommitted frozen manifest.');
        } catch (\PDOException $exception) {
            $this->assertSame(1205, $exception->errorInfo[1]);
        }
        if (! $firstSaleExists) {
            $readOnlyLookup = $sale;
            $readOnlyLookup['client_transaction_id'] = LocalOfflineSaleRecovery::MANIFEST[0];
            $readOnlyLookup['acknowledgement_only'] = true;
            try {
                $sync->synchronize($this->actor, $this->shift->posDevice, $readOnlyLookup);
                $this->fail('A cancellation acknowledgement lookup cannot post an orphaned sale.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertSame($after, $this->snapshot());
        }
        try {
            app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, LocalOfflineSaleRecovery::SALE, $sale['sale']);
            $this->fail('Cancelled UUID cannot become a sale.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('client_transaction_id', $exception->errors());
        }
        $outboxes = app(PosOfflineOutboxes::class);
        if ($firstSaleExists) {
            try {
                $recovery->archive($this->actor, $evidence, 'Refuse archival of an existing authoritative posting.', true);
                $this->fail('A posted transaction cannot be archived.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->assertSame('200.0000', app(PosShiftService::class)->expectedClosingCash($this->actor, (int) $this->shift->id));
            app(PosShiftService::class)->close($this->actor, (int) $this->shift->id,
                ['counted_cash' => '200', 'tender_counts' => [$this->method->id => '200']], (string) Str::uuid7());
            $this->assertSame('closed', $this->shift->fresh()->status);
            $nextShift = app(PosShiftService::class)->open($this->actor, (int) $this->shift->pos_device_id,
                (int) $this->cash->id, '200', (string) Str::uuid7());
            $nextScope = [...$sale['scope'], 'session_id' => (int) $nextShift->id];
            $nextOutbox = (string) Str::uuid7();
            $outboxes->register($this->actor, $nextShift->posDevice, $nextScope, $nextOutbox);
            $this->assertNotSame((int) $this->shift->id, (int) $nextShift->id);
            $this->assertDatabaseHas('pos_offline_outboxes', ['uuid' => LocalOfflineSaleRecovery::OUTBOX, 'pos_session_id' => $this->shift->id]);
        } else {
            $this->assertNull(DB::table('pos_offline_outboxes')->where('uuid', LocalOfflineSaleRecovery::OUTBOX)->value('sealed_at'));
            $archiveReason = 'Explicit authorization to archive the historical orphan without any current financial posting.';
            $archiveBefore = $this->snapshot();
            $this->assertNull($recovery->archive($this->actor, $evidence, $archiveReason));
            $this->assertSame($archiveBefore, $this->snapshot());
            try {
                $recovery->archive($unprivileged, $evidence, $archiveReason, true);
                $this->fail('Archival requires supervisor permission.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->shift->update(['opened_by' => $unprivileged->id]);
            try {
                $recovery->archive($this->actor, $evidence, $archiveReason, true);
                $this->fail('Archival must reject changed ownership.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $this->shift->update(['opened_by' => $this->actor->id]);
            $rawEvidence = json_encode($evidence, JSON_THROW_ON_ERROR);
            $archived = $recovery->archive($this->actor, $evidence, $archiveReason, true, $rawEvidence)->fresh();
            $this->assertTrue($recovery->isTerminal($archived, LocalOfflineSaleRecovery::OUTBOX));
            $this->assertSame($evidence, $archived->request_payload['evidence']);
            $this->assertSame($rawEvidence, $archived->request_payload['raw_evidence']);
            $this->assertSame($archived->id, $recovery->archive($this->actor, $evidence, $archiveReason, true)->id);
            $this->assertSame(1, DB::table('auth_events')->where('event', 'pos_local_historical_orphan_archived')->count());
            $this->assertSame(array_diff_key($archiveBefore, ['pos_transactions' => true]), array_diff_key($this->snapshot(), ['pos_transactions' => true]));
            $readOnlyLookup['acknowledgement_only'] = true;
            $this->assertSame('archived', $sync->synchronize($this->actor, $this->shift->posDevice, $readOnlyLookup)['status']);
            try {
                app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, LocalOfflineSaleRecovery::ORPHAN, $sale['sale']);
                $this->fail('An archived UUID must never post a sale.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('client_transaction_id', $exception->errors());
            }
            $this->assertSame(LocalOfflineSaleRecovery::MANIFEST, json_decode(DB::table('pos_offline_outboxes')->where('uuid', LocalOfflineSaleRecovery::OUTBOX)->value('transaction_ids'), true));
            $this->assertSame('100.0000', app(PosShiftService::class)->expectedClosingCash($this->actor, (int) $this->shift->id));
            app(PosShiftService::class)->close($this->actor, (int) $this->shift->id,
                ['counted_cash' => '100', 'tender_counts' => [$this->method->id => '100']], (string) Str::uuid7());
            $this->assertSame('closed', $this->shift->fresh()->status);
            $this->app->instance('env', 'production');
            $this->assertFalse($recovery->isTerminal($archived, LocalOfflineSaleRecovery::OUTBOX));
            try {
                $recovery->archive($this->actor, $evidence, $archiveReason, true);
                $this->fail('Production archival is forbidden.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->app->instance('env', 'testing');
        }
        $this->app->instance('env', 'production');
        $this->assertFalse($recovery->isTerminal($cancelled, LocalOfflineSaleRecovery::OUTBOX));
        $this->app->instance('env', 'testing');
    }

    public function test_offline_posting_cannot_be_adopted_by_another_registered_outbox(): void
    {
        $sale = $this->registeredOfflineSale();
        $sync = app(PosOfflineSaleSyncService::class);
        $sync->synchronize($this->actor, $this->shift->posDevice, $sale);
        $before = $this->snapshot();
        $other = (string) Str::uuid7();
        app(PosOfflineOutboxes::class)->register($this->actor, $this->shift->posDevice, $sale['scope'], $other);
        $sale['outbox_id'] = $other;
        try {
            $sync->synchronize($this->actor, $this->shift->posDevice, $sale);
            $this->fail('An acknowledged transaction cannot move between outboxes.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('outbox', $exception->errors());
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_shift_closes_with_pending_sales_and_late_sync_preserves_closing_snapshot(bool $countedIncludesPending): void
    {
        $sale = $this->registeredOfflineSale();
        $sale['client_occurred_at'] = now()->toIso8601String();
        $this->travel(2)->seconds();
        $closed = app(PosShiftService::class)->close($this->actor, (int) $this->shift->id,
            ['counted_cash' => $countedIncludesPending ? '100' : '0', 'tender_counts' => [], 'difference_reason' => 'Offline sale remains saved.'], (string) Str::uuid7());
        $this->assertSame('closed', $closed->status);
        $originalClose = $closed->fresh()->getAttributes();
        $tenders = DB::table('pos_session_tenders')->where('pos_session_id', $closed->id)->get()->toJson();
        $nextShift = $countedIncludesPending ? null : app(PosShiftService::class)->open($this->actor,
            (int) $closed->pos_device_id, (int) $this->cash->id, '0', (string) Str::uuid7());
        $this->travel(2)->days();
        $sync = app(PosOfflineSaleSyncService::class);
        $first = $sync->synchronize($this->actor, $this->shift->posDevice, $sale);
        $this->assertSame('completed', $first['status']);
        $this->assertSame($originalClose, $closed->fresh()->getAttributes());
        $this->assertSame($tenders, DB::table('pos_session_tenders')->where('pos_session_id', $closed->id)->get()->toJson());
        $posted = $this->snapshot();
        $this->assertSame($first, $sync->synchronize($this->actor, $this->shift->posDevice, $sale));
        $this->assertSame($posted, $this->snapshot());
        if ($nextShift !== null) {
            $this->assertSame('open', $nextShift->fresh()->status);
            $this->assertSame('0.0000', app(PosShiftService::class)->expectedClosingCash($this->actor, (int) $nextShift->id));
        }
        $summary = app(PosShiftService::class)->lateReconciliation($this->actor, (int) $closed->id);
        $this->assertSame(1, $summary['late_sales']);
        $this->assertSame('100.0000', $summary['late_amount']);
        $this->assertSame($countedIncludesPending ? '0.0000' : '-100.0000', $summary['cash_difference']);
        $this->assertSame(! $countedIncludesPending, $summary['requires_review']);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseHas('pos_transactions', ['client_transaction_id' => $sale['client_transaction_id'],
            'pos_session_id' => $closed->id, 'cashier_id' => $this->actor->id, 'pos_device_id' => $closed->pos_device_id]);
        $invalid = array_replace($sale, ['client_transaction_id' => (string) Str::uuid7(), 'client_occurred_at' => now()->toIso8601String()]);
        try {
            $sync->synchronize($this->actor, $this->shift->posDevice, $invalid);
            $this->fail('New sales after closure cannot be backfilled.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame($posted, $this->snapshot());
    }

    public function test_interrupted_offline_posting_rolls_back_and_keeps_the_outbox_blocking_until_retry(): void
    {
        $sale = $this->registeredOfflineSale();
        $before = $this->snapshot();
        $interrupt = true;
        Event::listen('eloquent.updated: '.PosTransaction::class, function (PosTransaction $transaction) use (&$interrupt): void {
            if ($interrupt && $transaction->sync_status === 'completed') {
                throw new \RuntimeException('Interrupted offline posting');
            }
        });
        $sync = app(PosOfflineSaleSyncService::class);
        try {
            $sync->synchronize($this->actor, $this->shift->posDevice, $sale);
            $this->fail('Expected posting interruption.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Interrupted offline posting', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseHas('pos_offline_outboxes', ['uuid' => $sale['outbox_id'], 'sealed_at' => null]);
        $interrupt = false;
        $this->assertSame('completed', $sync->synchronize($this->actor, $this->shift->posDevice, $sale)['status']);
        $posted = $this->snapshot();
        $sync->synchronize($this->actor, $this->shift->posDevice, $sale);
        $this->assertSame($posted, $this->snapshot());
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_offline_outbox_endpoints_preserve_branch_and_cashier_authorization(): void
    {
        $sale = $this->registeredOfflineSale();
        $outboxUrl = route('pos.offline.outbox', ['device' => $this->shift->pos_device_id]);
        app(LocationContext::class)->setFor($this->actor, (int) $this->branch->id);
        $this->postJson($outboxUrl, ['action' => 'register', 'scope' => $sale['scope'], 'outbox_id' => $sale['outbox_id']])->assertOk();
        foreach (['freeze', 'seal'] as $removedAction) {
            $this->postJson($outboxUrl, ['action' => $removedAction, 'scope' => $sale['scope'], 'outbox_id' => $sale['outbox_id']])
                ->assertUnprocessable()->assertJsonValidationErrors('action');
        }
        $missingId = $sale;
        unset($missingId['outbox_id']);
        $this->postJson(route('pos.offline.sync', ['device' => $this->shift->pos_device_id]), $missingId)
            ->assertUnprocessable();
        $otherBranch = Location::create(['name' => 'Other branch', 'type' => 'branch', 'is_active' => true]);
        $this->actor->locations()->attach($otherBranch);
        app(LocationContext::class)->setFor($this->actor, (int) $otherBranch->id);
        $this->actor->givePermissionTo(PosPermissions::all());
        $before = $this->snapshot();
        $this->postJson(route('pos.offline.sync', ['device' => $this->shift->pos_device_id]), $sale)->assertForbidden();
        foreach (['register', 'verify'] as $action) {
            $this->postJson($outboxUrl, ['action' => $action, 'scope' => $sale['scope'],
                'outbox_id' => $sale['outbox_id'], 'transaction_ids' => []])->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
        app(LocationContext::class)->setFor($this->actor, (int) $this->branch->id);
        $forged = $sale;
        $forged['scope']['cashier_id'] = User::factory()->create()->id;
        $this->postJson(route('pos.offline.sync', ['device' => $this->shift->pos_device_id]), $forged)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
        $this->postJson($outboxUrl, ['action' => 'verify', 'scope' => $sale['scope'],
            'outbox_id' => $sale['outbox_id'], 'transaction_ids' => []])->assertOk();
        $otherCashier = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $otherCashier->locations()->attach($otherBranch);
        $this->actingAs($otherCashier);
        app(LocationContext::class)->setFor($otherCashier, (int) $otherBranch->id);
        $otherCashier->givePermissionTo(PosPermissions::all());
        $this->postJson(route('pos.offline.sync', ['device' => $this->shift->pos_device_id]), $sale)->assertForbidden();
        $forged = $sale;
        $forged['scope']['cashier_id'] = (int) $otherCashier->id;
        $this->postJson(route('pos.offline.sync', ['device' => $this->shift->pos_device_id]), $forged)->assertForbidden();
        foreach (['register', 'verify'] as $action) {
            $this->postJson($outboxUrl, ['action' => $action, 'scope' => $forged['scope'],
                'outbox_id' => $sale['outbox_id'], 'transaction_ids' => []])->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_offline_context_is_bound_to_authorized_login_branch_device_and_shift(): void
    {
        $scope = ['branch_id' => (int) $this->branch->id, 'device_id' => (int) $this->shift->pos_device_id,
            'session_id' => (int) $this->shift->id, 'cashier_id' => (int) $this->actor->id];
        $request = Request::create('/pos-context-test');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $this->actor);
        $request->session()->put(LocationContext::SESSION_KEY, $this->branch->id);
        $context = app(BindPosOfflineContext::class);
        $first = $context->bind($request, $scope);
        $this->assertNotNull($first);
        $originalUuid = $this->shift->uuid;
        DB::table('pos_sessions')->where('id', $this->shift->id)->update(['uuid' => (string) Str::uuid7()]);
        $this->assertNotSame($first, $context->identity($request), 'A recreated database session with reused numeric IDs must invalidate its old context.');
        DB::table('pos_sessions')->where('id', $this->shift->id)->update(['uuid' => $originalUuid]);
        $response = $context->handle($request, fn () => response('OK'));
        $this->assertSame($first, $response->headers->getCookies()[0]->getValue());
        $request->session()->migrate();
        $this->assertNotSame($first, $context->identity($request));
        foreach (['branch_id', 'device_id', 'session_id', 'cashier_id'] as $field) {
            $forged = $scope;
            $forged[$field] += 10000;
            $this->assertThrows(fn () => $context->bind($request, $forged), HttpException::class);
        }
        $request->session()->put(LocationContext::SESSION_KEY, $this->branch->id + 10000);
        $this->assertNull($context->identity($request));
        $request->session()->put(LocationContext::SESSION_KEY, $this->branch->id);
        $other = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $request->setUserResolver(fn () => $other);
        $this->assertNull($context->identity($request));
        $request->setUserResolver(fn () => null);
        $this->assertNull($context->identity($request));
        $this->assertTrue($context->handle($request, fn () => response('OK'))->headers->getCookies()[0]->isCleared());
        $this->get(PosTerminal::getUrl())->assertOk()->assertPlainCookie('fox_pos_context');
    }

    #[TestWith(['en'])]
    #[TestWith(['ar'])]
    public function test_shift_close_action_accepts_reported_decimal_strings_and_maps_errors_independently(string $locale): void
    {
        app()->setLocale($locale);
        $this->variant->product()->update(['sale_price' => '5499']);
        $sale = $this->payload();
        $sale['tenders'][0]['amount'] = '5499';
        $sale['cash_received'] = '5499';
        app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $sale);
        $action = TestAction::make('closeShift')->table($this->shift);
        $page = Livewire::test(ListPosSessions::class);
        $page->callAction($action, data: ['closing_key' => (string) Str::uuid7(),
            'counted_cash' => 'EGP 32796', 'tender_counts' => [$this->method->id => '5499.0000']])
            ->assertHasActionErrors(['counted_cash']);
        $page = Livewire::test(ListPosSessions::class);
        $page->callAction($action, data: ['closing_key' => (string) Str::uuid7(),
            'counted_cash' => '32796.0000', 'tender_counts' => [$this->method->id => 'EGP 5499']])
            ->assertHasActionErrors(['tender_counts.'.$this->method->id]);
        $page = Livewire::test(ListPosSessions::class);
        $page->callAction($action, data: ['closing_key' => (string) Str::uuid7(),
            'counted_cash' => '32796.0000', 'tender_counts' => [$this->method->id => '5499.0000'],
            'difference_reason' => 'Decimal validation test'])->assertHasNoActionErrors();
        $this->assertSame('32796.0000', $this->shift->fresh()->counted_cash);
        $this->assertSame('5499.0000', $this->shift->tenders()->where('payment_method_id', $this->method->id)->value('verified_amount'));
        $this->assertSame('5499.0000', $this->shift->fresh()->expected_cash);
        $this->assertSame('27297.0000', $this->shift->fresh()->cash_difference);
    }

    public function test_terminal_quantity_controls_do_not_truncate_or_select_zero(): void
    {
        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('changeQuantity', (int) $this->variant->id, -1)
            ->assertSet('cart.'.$this->variant->id.'.quantity', 1)
            ->call('changeQuantity', (int) $this->variant->id, 1)
            ->assertSet('cart.'.$this->variant->id.'.quantity', 2);
        $terminal->set('cart.'.$this->variant->id.'.quantity', '1.5')
            ->call('changeQuantity', (int) $this->variant->id, 1)
            ->assertHasErrors(['quantity'])
            ->assertSet('cart.'.$this->variant->id.'.quantity', '1.5');
        $terminal->call('addProduct', (int) $this->variant->product_id)
            ->assertHasErrors(['quantity'])->assertSet('cart.'.$this->variant->id.'.quantity', '1.5');
        $terminal->call('changeQuantity', (int) $this->variant->id, 1.5)->assertStatus(422);
        $this->assertDatabaseCount('pos_transactions', 0);
    }

    public function test_terminal_adds_the_selected_variant_to_the_cart(): void
    {
        $size = Size::factory()->create(['is_active' => true]);
        $color = Color::factory()->create(['is_active' => true]);
        $otherVariant = ProductVariant::factory()->create([
            'product_id' => $this->variant->product_id,
            'size_id' => $size->id,
            'color_id' => $color->id,
            'sku' => 'POS-CART-SKU',
            'barcode' => 'POS-CART-BARCODE',
            'is_active' => true,
        ]);
        StockBalance::create([
            'variant_id' => $otherVariant->id,
            'location_id' => $this->branch->id,
            'quantity_on_hand' => '4',
            'quantity_reserved' => '0',
            'quantity_available' => '4',
        ]);

        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id, (int) $this->variant->id)
            ->call('addProduct', (int) $this->variant->product_id, (int) $otherVariant->id)
            ->assertHasNoErrors()
            ->assertSet('cart', [
                $this->variant->id => ['quantity' => 1, 'discount_id' => null],
                $otherVariant->id => ['quantity' => 1, 'discount_id' => null],
            ])
            ->assertSet('cartQuote.total_amount', '200.0000');

        $items = collect($terminal->get('cartQuote.items'))->keyBy('variant_id');
        $this->assertCount(2, $items);
        $this->assertSame('POS-CART-SKU', $items->get($otherVariant->id)['sku']);
        $this->assertSame('POS-CART-BARCODE', $items->get($otherVariant->id)['barcode']);
        $this->assertSame($size->name, $items->get($otherVariant->id)['size']);
        $this->assertSame($color->name, $items->get($otherVariant->id)['color']);

        $this->assertDatabaseCount('pos_transactions', 0);
    }

    public function test_terminal_quantity_input_validates_whole_units_and_available_stock(): void
    {
        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id, (int) $this->variant->id)
            ->call('setQuantity', (int) $this->variant->id, '5')
            ->assertHasNoErrors()
            ->assertSet('cart.'.$this->variant->id.'.quantity', '5')
            ->assertSet('cartQuote.total_amount', '500.0000');

        $terminal->call('setQuantity', (int) $this->variant->id, '11')
            ->assertHasErrors(['cart.'.$this->variant->id.'.quantity'])
            ->assertSet('cart.'.$this->variant->id.'.quantity', '5');

        $terminal->call('setQuantity', (int) $this->variant->id, '1.5')
            ->assertHasErrors(['quantity'])
            ->assertSet('cart.'.$this->variant->id.'.quantity', '5');

        $this->assertDatabaseCount('pos_transactions', 0);
    }

    public function test_offline_return_sync_posts_cash_refund_for_bank_transfer_sale_idempotently(): void
    {
        $shifts = app(PosShiftService::class);
        $shifts->close($this->actor, (int) $this->shift->id, [
            'counted_cash' => '0',
            'tender_counts' => [],
        ], (string) Str::uuid7());
        $treasury = app(TreasuryService::class);
        $opening = $treasury->createDraft($this->actor, [
            'type' => 'opening_balance',
            'account_id' => (int) $this->cash->id,
            'amount' => '100',
            'effective_date' => today()->toDateString(),
            'reason' => 'Fund cash drawer for offline refund test',
        ], (string) Str::uuid7());
        $treasury->post($this->actor, $opening);
        $this->shift = $shifts->open(
            $this->actor,
            (int) $this->shift->pos_device_id,
            (int) $this->cash->id,
            '100',
            (string) Str::uuid7(),
        );

        $bankTransfer = PaymentMethod::factory()->create([
            'type' => 'bank_transfer',
            'requires_reference' => true,
            'available_in_pos' => true,
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $this->actor,
            $this->shift->posDevice,
            (int) $bankTransfer->id,
            null,
        );
        $salePayload = $this->payload();
        $salePayload['tenders'] = [[
            'payment_method_id' => (int) $bankTransfer->id,
            'amount' => '100',
            'external_reference' => 'BANK-TRANSFER-SALE',
        ]];
        $salePayload['cash_received'] = '0';
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $salePayload,
        );
        $invoice = $sale->salesInvoice;
        $payment = Payment::query()->where('pos_transaction_id', $sale->id)->sole();
        $sourceLines = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]));
        $this->assertSame('1.0000', $sourceLines[$invoice->id][0]['sold_quantity']);
        $this->assertSame('0.0000', $sourceLines[$invoice->id][0]['returned_quantity']);
        $this->assertSame('1.0000', $sourceLines[$invoice->id][0]['remaining_quantity']);
        $scope = [
            'branch_id' => (int) $this->branch->id,
            'device_id' => (int) $this->shift->pos_device_id,
            'session_id' => (int) $this->shift->id,
            'cashier_id' => (int) $this->actor->id,
        ];
        $authorization = app(PosOfflineAuthorizationLease::class)->issue($this->actor, $scope);
        $this->assertTrue($authorization['can_create_returns']);
        $sourceLine = $sale->result_payload['return_lines'][0];
        $envelope = [
            'client_transaction_id' => (string) Str::uuid7(),
            'source_client_transaction_id' => $sale->client_transaction_id,
            'client_occurred_at' => now()->toIso8601String(),
            'authorization_token' => $authorization['token'],
            'scope' => $scope,
            'return' => [
                'return_date' => today()->toDateString(),
                'reason' => 'Return from POS',
                'notes' => null,
                'refund_payment_method_id' => (int) $this->method->id,
                'items' => [[
                    'sales_delivery_item_id' => $sourceLine['sales_delivery_item_id'],
                    'sales_invoice_item_id' => $sourceLine['sales_invoice_item_id'],
                    'quantity' => '1.0000',
                    'disposition' => 'restock',
                    'notes' => null,
                ]],
            ],
        ];
        $stockMovementCount = DB::table('stock_movements')->count();
        $treasuryEntryCount = DB::table('treasury_entries')->count();
        $creditNoteCount = DB::table('sales_credit_notes')->count();
        $sync = app(PosOfflineReturnSyncService::class);
        $beforeInvalid = $this->snapshot();
        foreach (['0.001', '0.0002', '1.5', '2.25', '1.00001', '0', '-1'] as $quantity) {
            $invalid = $envelope;
            $invalid['return']['items'][0]['quantity'] = $quantity;
            try {
                $sync->synchronize($this->actor, $this->shift->posDevice, $invalid);
                $this->fail('A non-whole POS return quantity was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('return.items.0.quantity', $exception->errors());
            }
        }
        $this->assertSame($beforeInvalid, $this->snapshot());
        $this->assertDatabaseCount('sales_returns', 0);
        $first = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);
        $retry = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);

        $this->assertSame('completed', $first['status']);
        $this->assertSame($first['transaction_uuid'], $retry['transaction_uuid']);
        $this->assertSame('posted', $first['result']['return_status']);
        $this->assertSame('posted', $first['result']['credit_note_status']);
        $this->assertSame('posted', $first['result']['refund_status']);
        $this->assertSame('posted', $first['result']['inventory_status']);
        $this->assertDatabaseCount('sales_returns', 1);
        $this->assertDatabaseCount('pos_transactions', 2);
        $this->assertSame($stockMovementCount + 1, DB::table('stock_movements')->count());
        $this->assertSame($treasuryEntryCount + 1, DB::table('treasury_entries')->count());
        $this->assertSame($creditNoteCount + 1, DB::table('sales_credit_notes')->count());
        $this->assertDatabaseCount('payment_refunds', 1);
        $refund = PaymentRefund::query()->where('payment_id', $payment->id)->sole();
        $this->assertSame('posted', $refund->status);
        $this->assertSame((int) $this->method->id, (int) $refund->payment_method_id);
        $this->assertSame((int) $this->cash->id, (int) $refund->treasury_account_id);
        $this->assertSame('0.0000', $treasury->balance($this->actor, $this->cash));
        $this->assertSame('posted', SalesReturn::query()->where('uuid', $first['result']['return_uuid'])->sole()->status);

        $invalid = $envelope;
        $invalid['client_transaction_id'] = (string) Str::uuid7();
        $invalid['return']['items'][0]['quantity'] = '2.0000';
        try {
            $sync->synchronize($this->actor, $this->shift->posDevice, $invalid);
            $this->fail('A return quantity exceeding the original sale was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('sales_returns', 1);
        }

        $this->actor->revokePermissionTo(PosPermissions::RETURNS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        RequestAuthorizationFacts::forget(schemaChanged: false);
        $this->actor->unsetRelation('roles')->unsetRelation('permissions');
        auth()->user()?->unsetRelation('roles')->unsetRelation('permissions');
        $this->assertFalse($this->actor->can(PosPermissions::RETURNS));
        RequestAuthorizationFacts::forget(schemaChanged: false);
        RequestAuthorizationFacts::forget(schemaChanged: false);
        $this->assertFalse(app(PosOfflineAuthorizationLease::class)->issue($this->actor, $scope)['can_create_returns']);
        $revoked = $envelope;
        $revoked['client_transaction_id'] = (string) Str::uuid7();
        try {
            $sync->synchronize($this->actor, $this->shift->posDevice, $revoked);
            $this->fail('A revoked POS return permission was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('sales_returns', 1);
        $return = SalesReturn::query()->where('uuid', $first['result']['return_uuid'])->firstOrFail();
        $this->assertSame('posted', $return->status);
    }

    #[TestWith([false, false, false])]
    #[TestWith([true, false, false])]
    #[TestWith([false, true, false])]
    #[TestWith([true, true, false])]
    #[TestWith([false, false, true])]
    #[TestWith([true, false, true])]
    public function test_pos_return_uses_independent_refund_methods(bool $offline, bool $splitReceipts, bool $walletOnly): void
    {
        $wallet = PaymentMethod::factory()->create(['type' => 'wallet', 'requires_reference' => true, 'available_in_pos' => true]);
        app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $wallet->id, null);
        $saleData = $this->payload();
        if ($splitReceipts) {
            $saleData['tenders'] = [
                ['payment_method_id' => $this->method->id, 'amount' => '60'],
                ['payment_method_id' => $wallet->id, 'amount' => '40', 'external_reference' => 'SALE-WALLET'],
            ];
            $saleData['cash_received'] = '60';
        }
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $saleData);
        $originalPayments = Payment::where('pos_transaction_id', $sale->id)->orderBy('id')->get()->toJson();
        $line = $sale->result_payload['return_lines'][0];
        $refundPayments = $walletOnly ? [
            ['payment_method_id' => (int) $wallet->id, 'amount' => '100', 'external_reference' => 'RETURN-WALLET'],
        ] : [
            ['payment_method_id' => (int) $this->method->id, 'amount' => '30.1234', 'external_reference' => null],
            ['payment_method_id' => (int) $wallet->id, 'amount' => '69.8766', 'external_reference' => 'RETURN-WALLET'],
        ];
        $data = [
            'refund_payments' => $refundPayments,
            'reason' => 'Split refund',
            'items' => [[
                'sales_delivery_item_id' => $line['sales_delivery_item_id'],
                'sales_invoice_item_id' => $line['sales_invoice_item_id'],
                'quantity' => '1', 'disposition' => 'restock', 'notes' => null,
            ]],
        ];
        $key = (string) Str::uuid7();
        if ($offline) {
            $scope = ['branch_id' => (int) $this->branch->id, 'device_id' => (int) $this->shift->pos_device_id,
                'session_id' => (int) $this->shift->id, 'cashier_id' => (int) $this->actor->id];
            $envelope = ['client_transaction_id' => $key, 'source_client_transaction_id' => $sale->client_transaction_id,
                'client_occurred_at' => now()->toIso8601String(), 'scope' => $scope,
                'authorization_token' => app(PosOfflineAuthorizationLease::class)->issue($this->actor, $scope)['token'],
                'return' => $data + ['return_date' => today()->toDateString()]];
            $complete = fn (): array => app(PosOfflineReturnSyncService::class)->synchronize($this->actor, $this->shift->posDevice, $envelope);
        } else {
            request()->setMethod('POST');
            $complete = fn (): array => app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, $key,
                $data + ['sales_invoice_id' => (int) $sale->sales_invoice_id]);
        }
        $first = $complete();
        $beforeReplay = $this->snapshot();
        $retry = $complete();
        $this->assertSame($first['result'], $retry['result']);
        $this->assertSame($beforeReplay, $this->snapshot());
        $this->assertSame('posted', $first['result']['refund_status']);
        $this->assertSame('100.0000', $first['result']['refund_amount']);
        $refunds = PaymentRefund::query()->get();
        $this->assertCount($walletOnly ? 1 : ($splitReceipts ? 3 : 2), $refunds);
        $this->assertSame($walletOnly ? '100.0000' : '69.8766', (string) $refunds->where('payment_method_id', $wallet->id)
            ->reduce(fn (BigDecimal $sum, PaymentRefund $refund): BigDecimal => $sum->plus($refund->amount), BigDecimal::of('0.0000')));
        $this->assertDatabaseHas('payment_refunds', ['payment_method_id' => $wallet->id, 'external_reference' => 'RETURN-WALLET', 'status' => 'posted']);
        $this->assertSame($originalPayments, Payment::where('pos_transaction_id', $sale->id)->orderBy('id')->get()->toJson());
        $cashCollected = $splitReceipts ? '60' : '100';
        $this->assertSame((string) BigDecimal::of($cashCollected)->minus($walletOnly ? '0' : '30.1234')->toScale(4), app(TreasuryService::class)->balance($this->actor, $this->cash));
        $this->assertSame('10.0000', StockBalance::where('variant_id', $this->variant->id)->where('location_id', $this->branch->id)->sole()->quantity_on_hand);
        $this->assertDatabaseCount('sales_returns', 1);
        $this->assertDatabaseCount('sales_credit_notes', 1);
    }

    #[TestWith(['under'])]
    #[TestWith(['over'])]
    #[TestWith(['duplicate'])]
    #[TestWith(['zero'])]
    #[TestWith(['precision'])]
    #[TestWith(['missing_reference'])]
    #[TestWith(['unconfigured'])]
    #[TestWith(['second_refund_failure'])]
    public function test_invalid_split_refund_rolls_back_entire_return(string $case): void
    {
        $wallet = PaymentMethod::factory()->create(['type' => 'wallet', 'requires_reference' => true, 'available_in_pos' => true]);
        if ($case !== 'unconfigured') {
            app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $wallet->id, null);
        }
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $line = $sale->result_payload['return_lines'][0];
        $payments = [
            ['payment_method_id' => (int) $this->method->id, 'amount' => '30'],
            ['payment_method_id' => (int) $wallet->id, 'amount' => '70', 'external_reference' => 'RETURN-WALLET'],
        ];
        match ($case) {
            'under' => $payments[1]['amount'] = '69',
            'over' => $payments[1]['amount'] = '71',
            'duplicate' => $payments[1]['payment_method_id'] = (string) $this->method->id,
            'zero' => $payments[0]['amount'] = '0',
            'precision' => $payments[0]['amount'] = '30.00001',
            'missing_reference' => $payments[1]['external_reference'] = '',
            default => null,
        };
        $before = $this->snapshot();
        $event = 'eloquent.created: '.PaymentRefund::class;
        $created = 0;
        if ($case === 'second_refund_failure') {
            Event::listen($event, function () use (&$created): void {
                if (++$created === 2) {
                    throw ValidationException::withMessages(['refund' => 'Injected later refund failure.']);
                }
            });
        }
        request()->setMethod('POST');
        try {
            $this->assertThrows(fn () => app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id,
                (string) Str::uuid7(), ['sales_invoice_id' => (int) $sale->sales_invoice_id, 'refund_payments' => $payments,
                    'reason' => 'Invalid split refund', 'items' => [[
                        'sales_delivery_item_id' => $line['sales_delivery_item_id'], 'sales_invoice_item_id' => $line['sales_invoice_item_id'],
                        'quantity' => '1', 'disposition' => 'restock',
                    ]]]), ValidationException::class);
        } finally {
            if ($case === 'second_refund_failure') {
                Event::forget($event);
            }
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('sales_returns', 0);
        $this->assertDatabaseCount('sales_credit_notes', 0);
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    #[TestWith(['ar'])]
    #[TestWith(['en'])]
    public function test_return_modal_allocates_refund_between_cash_and_wallet(string $locale): void
    {
        app()->setLocale($locale);
        $wallet = PaymentMethod::factory()->create(['type' => 'wallet', 'requires_reference' => true, 'available_in_pos' => true]);
        app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $wallet->id, null);
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $line = $sale->result_payload['return_lines'][0];
        $returnPage = Livewire::test(PosReturns::class)->call('selectInvoice', (int) $sale->sales_invoice_id)->call('openReturnModal')
            ->set('posReturnLines.'.$line['sales_delivery_item_id'].'.selected', true)
            ->assertSet('posRefundPayments.0.amount', '100')
            ->set('posRefundPayments.0.payment_method_id', (int) $this->method->id)
            ->set('posRefundPayments.0.amount', '30')
            ->callAction('addReturnRefund')
            ->assertSet('posRefundPayments.1.amount', '70')
            ->callAction('removeReturnRefund', arguments: ['index' => 1])
            ->assertSet('posRefundPayments.0.amount', '100')
            ->set('posRefundPayments.0.amount', '30')
            ->callAction('addReturnRefund')
            ->set('posRefundPayments.1.external_reference', 'WALLET-UI')
            ->set('posReturnReason', 'Split refund from modal');
        $this->assertInstanceOf(TextInput::class, $returnPage->instance()->getSchemaComponent('returnForm.quantity-'.$line['sales_delivery_item_id']));
        $this->assertInstanceOf(Select::class, $returnPage->instance()->getSchemaComponent('returnForm.method-0'));
        $this->assertInstanceOf(Textarea::class, $returnPage->instance()->getSchemaComponent('returnForm.reason'));
        File::ensureDirectoryExists(storage_path('framework/testing'));
        $preview = new \DOMDocument;
        $preview->loadHTML('<?xml encoding="UTF-8">'.$returnPage->html(), LIBXML_NOERROR | LIBXML_NOWARNING);
        foreach (['input', 'select', 'textarea'] as $tag) {
            foreach ($preview->getElementsByTagName($tag) as $element) {
                foreach ($element->attributes as $attribute) {
                    if (! str_starts_with($attribute->name, 'wire:model')) {
                        continue;
                    }
                    $state = data_get($returnPage->instance(), $attribute->value);
                    if ($tag === 'select') {
                        foreach ($element->getElementsByTagName('option') as $option) {
                            if ($option->getAttribute('value') === (string) $state) {
                                $option->setAttribute('selected', 'selected');
                            } else {
                                $option->removeAttribute('selected');
                            }
                        }
                    } elseif ($element->getAttribute('type') === 'checkbox') {
                        if ($state) {
                            $element->setAttribute('checked', 'checked');
                        }
                    } elseif ($tag === 'textarea') {
                        $element->nodeValue = (string) $state;
                    } else {
                        $element->setAttribute('value', (string) $state);
                    }
                    break;
                }
            }
        }
        File::put(storage_path('framework/testing/pos-return-modal-'.$locale.'.html'), $preview->saveHTML());
        $returnPage->call('submitPosReturn')->assertHasNoErrors()->assertSet('showReturnModal', false)
            ->assertNotified(__('pos.invoice_search.return_saved'));
        $this->assertDatabaseHas('payment_refunds', ['payment_method_id' => $this->method->id, 'amount' => '30.0000', 'status' => 'posted']);
        $this->assertDatabaseHas('payment_refunds', ['payment_method_id' => $wallet->id, 'amount' => '70.0000', 'external_reference' => 'WALLET-UI', 'status' => 'posted']);
    }

    public function test_return_modal_preserves_quantity_and_allocation_validation(): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $line = $sale->result_payload['return_lines'][0];
        $page = Livewire::test(PosReturns::class)->call('selectInvoice', (int) $sale->sales_invoice_id)->call('openReturnModal')
            ->set('posReturnLines.'.$line['sales_delivery_item_id'].'.selected', true)
            ->set('posReturnReason', 'Quantity validation')
            ->set('posReturnLines.'.$line['sales_delivery_item_id'].'.quantity', '0.5')
            ->call('submitPosReturn')->assertHasErrors(['items.0.quantity']);
        $this->assertDatabaseCount('sales_returns', 0);
        $page->call('closeReturnModal')->call('openReturnModal')
            ->assertSet('posRefundPayments.0.amount', '0')
            ->assertSet('posReturnLines.'.$line['sales_delivery_item_id'].'.quantity', '1')
            ->set('posReturnLines.'.$line['sales_delivery_item_id'].'.selected', true)
            ->set('posReturnReason', 'Quantity validation')
            ->set('posRefundPayments.0.amount', '99')->call('submitPosReturn')->assertHasErrors(['posRefundPayments']);
        $this->assertDatabaseCount('payment_refunds', 0);
        $page->set('posRefundPayments.0.amount', '100')->call('submitPosReturn')->assertHasNoErrors()->assertSet('showReturnModal', false);
        $this->assertDatabaseCount('payment_refunds', 1);
    }

    public function test_offline_return_sync_splits_refund_across_original_sale_tenders(): void
    {
        $wallet = PaymentMethod::factory()->create([
            'name' => 'Vodafone Cash',
            'type' => 'wallet',
            'requires_reference' => true,
            'available_in_pos' => true,
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $this->actor,
            $this->shift->posDevice,
            (int) $wallet->id,
            null,
        );
        $salePayload = $this->payload();
        $salePayload['tenders'] = [
            ['payment_method_id' => (int) $this->method->id, 'amount' => '60'],
            ['payment_method_id' => (int) $wallet->id, 'amount' => '40', 'external_reference' => 'WALLET-SALE-01'],
        ];
        $salePayload['cash_received'] = '60';
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $salePayload,
        );
        $payments = Payment::query()->where('pos_transaction_id', $sale->id)->orderBy('id')->get();
        $this->assertCount(2, $payments);
        $this->assertSame(['60.0000', '40.0000'], $payments->pluck('base_amount')->all());

        $scope = [
            'branch_id' => (int) $this->branch->id,
            'device_id' => (int) $this->shift->pos_device_id,
            'session_id' => (int) $this->shift->id,
            'cashier_id' => (int) $this->actor->id,
        ];
        $authorization = app(PosOfflineAuthorizationLease::class)->issue($this->actor, $scope);
        $sourceLine = $sale->result_payload['return_lines'][0];
        $envelope = [
            'client_transaction_id' => (string) Str::uuid7(),
            'source_client_transaction_id' => $sale->client_transaction_id,
            'client_occurred_at' => now()->toIso8601String(),
            'authorization_token' => $authorization['token'],
            'scope' => $scope,
            'return' => [
                'return_date' => today()->toDateString(),
                'reason' => 'Return from POS',
                'notes' => 'offline return synchronization test',
                'refund_payment_method_id' => (int) $wallet->id,
                'external_reference' => 'VODAFONE-RETURN-01',
                'items' => [[
                    'sales_delivery_item_id' => $sourceLine['sales_delivery_item_id'],
                    'sales_invoice_item_id' => $sourceLine['sales_invoice_item_id'],
                    'quantity' => '1.0000',
                    'disposition' => 'restock',
                    'notes' => null,
                ]],
            ],
        ];
        $stockMovementCount = DB::table('stock_movements')->count();
        $treasuryOperationCount = DB::table('treasury_operations')->count();
        $treasuryEntryCount = DB::table('treasury_entries')->count();
        $creditNoteCount = DB::table('sales_credit_notes')->count();
        $sync = app(PosOfflineReturnSyncService::class);
        $first = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);
        $retry = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);

        $this->assertSame('completed', $first['status']);
        $this->assertSame($first['transaction_uuid'], $retry['transaction_uuid']);
        $this->assertSame('posted', $first['result']['refund_status']);
        $this->assertCount(2, $first['result']['refund_numbers']);
        $refunds = PaymentRefund::query()->whereIn('payment_id', $payments->modelKeys())->orderBy('payment_id')->get();
        $this->assertCount(2, $refunds);
        $this->assertSame(['60.0000', '40.0000'], $refunds->pluck('amount')->all());
        $this->assertSame($payments->modelKeys(), $refunds->pluck('payment_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([(int) $wallet->id, (int) $wallet->id], $refunds->pluck('payment_method_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(['posted', 'posted'], $refunds->pluck('status')->all());
        $this->assertSame([null, null], $refunds->pluck('treasury_account_id')->all());
        $this->assertSame($stockMovementCount + 1, DB::table('stock_movements')->count());
        $this->assertSame($treasuryOperationCount, DB::table('treasury_operations')->count());
        $this->assertSame($treasuryEntryCount, DB::table('treasury_entries')->count());
        $this->assertSame($creditNoteCount + 1, DB::table('sales_credit_notes')->count());
        $this->assertDatabaseCount('sales_returns', 1);
        $this->assertDatabaseCount('pos_transactions', 2);
        $this->assertDatabaseHas('sales_returns', [
            'uuid' => $first['result']['return_uuid'],
            'notes' => 'offline return synchronization test',
        ]);
    }

    public function test_online_full_return_splits_refund_across_original_sale_tenders(): void
    {
        $wallet = PaymentMethod::factory()->create([
            'name' => 'Vodafone Cash',
            'type' => 'wallet',
            'requires_reference' => true,
            'available_in_pos' => true,
            'surcharge_enabled' => true,
            'surcharge_type' => 'fixed',
            'surcharge_value' => '5',
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $this->actor,
            $this->shift->posDevice,
            (int) $wallet->id,
            null,
        );
        $salePayload = $this->payload();
        $salePayload['tenders'] = [
            ['payment_method_id' => (int) $this->method->id, 'amount' => '60'],
            ['payment_method_id' => (int) $wallet->id, 'amount' => '40', 'external_reference' => 'WALLET-SALE-02'],
        ];
        $salePayload['cash_received'] = '60';
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $salePayload,
        );
        $payments = Payment::query()->where('pos_transaction_id', $sale->id)->orderBy('id')->get();
        $this->assertSame(['60.0000', '40.0000'], $payments->pluck('base_amount')->all());
        $this->assertSame(['60.0000', '45.0000'], $payments->pluck('amount')->all());
        $sourceLine = $sale->result_payload['return_lines'][0];
        $returnPage = Livewire::test(PosReturns::class)
            ->call('selectInvoice', (int) $sale->sales_invoice_id)
            ->call('openReturnModal')
            ->set('posReturnLines.'.$sourceLine['sales_delivery_item_id'].'.selected', true)
            ->set('posReturnReason', 'Customer return')
            ->set('posRefundPaymentId', (int) $wallet->id)
            ->set('posRefundExternalReference', 'WALLET-RETURN-02');
        $returnId = $returnPage->instance()->posReturnIdempotencyKey;
        $stockMovementCount = DB::table('stock_movements')->count();
        $treasuryOperationCount = DB::table('treasury_operations')->count();
        $treasuryEntryCount = DB::table('treasury_entries')->count();
        $returnPage->call('submitPosReturn')
            ->assertHasNoErrors()
            ->assertNotified(__('pos.invoice_search.return_saved'))
            ->assertSet('showReturnModal', false);
        $first = ['result' => $returnPage->instance()->posReturnReceipt];
        request()->setMethod('POST');
        $retry = app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, $returnId, [
            'sales_invoice_id' => (int) $sale->sales_invoice_id,
            'refund_payment_method_id' => (int) $wallet->id,
            'external_reference' => 'WALLET-RETURN-02',
            'reason' => 'Customer return',
            'items' => [[
                'sales_delivery_item_id' => $sourceLine['sales_delivery_item_id'],
                'sales_invoice_item_id' => $sourceLine['sales_invoice_item_id'],
                'quantity' => '1.0000',
                'disposition' => 'restock',
                'notes' => null,
            ]],
        ]);

        $this->assertSame($first['result']['return_uuid'], $retry['result']['return_uuid']);
        $this->assertSame('posted', $first['result']['refund_status']);
        $this->assertSame('100.0000', $first['result']['refund_amount']);
        $this->assertCount(2, $first['result']['refund_numbers']);
        $refunds = PaymentRefund::query()->whereIn('payment_id', $payments->modelKeys())->orderBy('payment_id')->get();
        $this->assertSame(['60.0000', '40.0000'], $refunds->pluck('amount')->all());
        $this->assertSame($payments->modelKeys(), $refunds->pluck('payment_id')->all());
        $this->assertSame([(int) $wallet->id, (int) $wallet->id], $refunds->pluck('payment_method_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(['posted', 'posted'], $refunds->pluck('status')->all());
        $this->assertSame($stockMovementCount + 1, DB::table('stock_movements')->count());
        $this->assertSame($treasuryOperationCount, DB::table('treasury_operations')->count());
        $this->assertSame($treasuryEntryCount, DB::table('treasury_entries')->count());
        $this->assertDatabaseCount('sales_returns', 1);
        $this->assertDatabaseCount('sales_credit_notes', 1);
        $this->assertDatabaseCount('pos_transactions', 2);
    }

    public function test_online_partial_returns_respect_prior_refunds_across_original_tenders(): void
    {
        $wallet = PaymentMethod::factory()->create([
            'name' => 'Vodafone Cash',
            'type' => 'wallet',
            'requires_reference' => true,
            'available_in_pos' => true,
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $this->actor,
            $this->shift->posDevice,
            (int) $wallet->id,
            null,
        );
        $salePayload = $this->payload();
        $salePayload['items'][0]['quantity'] = '2';
        $salePayload['tenders'] = [
            ['payment_method_id' => (int) $this->method->id, 'amount' => '60'],
            ['payment_method_id' => (int) $wallet->id, 'amount' => '140', 'external_reference' => 'WALLET-SALE-04'],
        ];
        $salePayload['cash_received'] = '60';
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $salePayload,
        );
        $payments = Payment::query()->where('pos_transaction_id', $sale->id)->orderBy('id')->get();
        $sourceLine = $sale->result_payload['return_lines'][0];
        $returnData = [
            'sales_invoice_id' => (int) $sale->sales_invoice_id,
            'refund_payment_method_id' => (int) $wallet->id,
            'external_reference' => 'WALLET-PARTIAL-RETURN-04',
            'reason' => 'Partial customer return',
            'items' => [[
                'sales_delivery_item_id' => $sourceLine['sales_delivery_item_id'],
                'sales_invoice_item_id' => $sourceLine['sales_invoice_item_id'],
                'quantity' => '1',
                'disposition' => 'restock',
                'notes' => null,
            ]],
        ];
        request()->setMethod('POST');
        $service = app(PosSalesReturnService::class);
        $firstId = (string) Str::uuid7();
        $first = $service->complete($this->actor, (int) $this->shift->id, $firstId, $returnData);
        $retry = $service->complete($this->actor, (int) $this->shift->id, $firstId, $returnData);
        $returnData['external_reference'] = 'WALLET-PARTIAL-RETURN-05';
        $second = $service->complete($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $returnData);

        $this->assertSame($first['transaction_uuid'], $retry['transaction_uuid']);
        $this->assertSame('100.0000', $first['result']['refund_amount']);
        $this->assertCount(2, $first['result']['refund_numbers']);
        $this->assertSame('100.0000', $second['result']['refund_amount']);
        $this->assertCount(1, $second['result']['refund_numbers']);
        $refunds = PaymentRefund::query()->whereIn('payment_id', $payments->modelKeys())->orderBy('id')->get();
        $this->assertSame(['60.0000', '40.0000', '100.0000'], $refunds->pluck('amount')->all());
        $this->assertSame([
            (int) $payments[0]->id,
            (int) $payments[1]->id,
            (int) $payments[1]->id,
        ], $refunds->pluck('payment_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([(int) $wallet->id, (int) $wallet->id, (int) $wallet->id], $refunds->pluck('payment_method_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertDatabaseCount('sales_returns', 2);
        $this->assertDatabaseCount('sales_credit_notes', 2);
        $this->assertDatabaseCount('pos_transactions', 3);
    }

    public function test_multi_receipt_pos_return_rolls_back_if_a_later_refund_fails(): void
    {
        $wallet = PaymentMethod::factory()->create([
            'name' => 'Vodafone Cash',
            'type' => 'wallet',
            'requires_reference' => true,
            'available_in_pos' => true,
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $this->actor,
            $this->shift->posDevice,
            (int) $wallet->id,
            null,
        );
        $salePayload = $this->payload();
        $salePayload['tenders'] = [
            ['payment_method_id' => (int) $this->method->id, 'amount' => '60'],
            ['payment_method_id' => (int) $wallet->id, 'amount' => '40', 'external_reference' => 'WALLET-SALE-06'],
        ];
        $salePayload['cash_received'] = '60';
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $salePayload,
        );
        $sourceLine = $sale->result_payload['return_lines'][0];
        $returnId = (string) Str::uuid7();
        $returnData = [
            'sales_invoice_id' => (int) $sale->sales_invoice_id,
            'refund_payment_method_id' => (int) $wallet->id,
            'external_reference' => 'WALLET-RETURN-06',
            'reason' => 'Customer return',
            'items' => [[
                'sales_delivery_item_id' => $sourceLine['sales_delivery_item_id'],
                'sales_invoice_item_id' => $sourceLine['sales_invoice_item_id'],
                'quantity' => '1',
                'disposition' => 'restock',
                'notes' => null,
            ]],
        ];
        $before = $this->snapshot();
        $createdRefunds = 0;
        $event = 'eloquent.created: '.PaymentRefund::class;
        Event::listen($event, function () use (&$createdRefunds): void {
            $createdRefunds++;
            if ($createdRefunds === 2) {
                throw ValidationException::withMessages(['refund' => 'Injected second settlement failure.']);
            }
        });
        request()->setMethod('POST');
        try {
            $this->assertThrows(
                fn () => app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, $returnId, $returnData),
                ValidationException::class,
            );
        } finally {
            Event::forget($event);
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('sales_returns', 0);
        $this->assertDatabaseCount('sales_credit_notes', 0);
        $this->assertDatabaseCount('payment_refunds', 0);

        $result = app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, $returnId, $returnData);
        $this->assertSame('posted', $result['result']['refund_status']);
        $this->assertDatabaseCount('sales_returns', 1);
        $this->assertDatabaseCount('sales_credit_notes', 1);
        $this->assertDatabaseCount('payment_refunds', 2);
    }

    public function test_offline_partial_return_splits_selected_refund_method_across_tenders(): void
    {
        $wallet = PaymentMethod::factory()->create([
            'name' => 'Vodafone Cash',
            'type' => 'wallet',
            'requires_reference' => true,
            'available_in_pos' => true,
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $this->actor,
            $this->shift->posDevice,
            (int) $wallet->id,
            null,
        );
        $salePayload = $this->payload();
        $salePayload['items'][0]['quantity'] = '2';
        $salePayload['tenders'] = [
            ['payment_method_id' => (int) $this->method->id, 'amount' => '60'],
            ['payment_method_id' => (int) $wallet->id, 'amount' => '140', 'external_reference' => 'WALLET-SALE-03'],
        ];
        $salePayload['cash_received'] = '60';
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $salePayload,
        );
        $payments = Payment::query()->where('pos_transaction_id', $sale->id)->orderBy('id')->get();
        $scope = [
            'branch_id' => (int) $this->branch->id,
            'device_id' => (int) $this->shift->pos_device_id,
            'session_id' => (int) $this->shift->id,
            'cashier_id' => (int) $this->actor->id,
        ];
        $authorization = app(PosOfflineAuthorizationLease::class)->issue($this->actor, $scope);
        $sourceLine = $sale->result_payload['return_lines'][0];
        $envelope = [
            'client_transaction_id' => (string) Str::uuid7(),
            'source_client_transaction_id' => $sale->client_transaction_id,
            'client_occurred_at' => now()->toIso8601String(),
            'authorization_token' => $authorization['token'],
            'scope' => $scope,
            'return' => [
                'return_date' => today()->toDateString(),
                'reason' => 'Partial offline return',
                'notes' => 'one of the original units',
                'refund_payment_method_id' => (int) $wallet->id,
                'external_reference' => 'WALLET-RETURN-03',
                'items' => [[
                    'sales_delivery_item_id' => $sourceLine['sales_delivery_item_id'],
                    'sales_invoice_item_id' => $sourceLine['sales_invoice_item_id'],
                    'quantity' => '1.0000',
                    'disposition' => 'restock',
                    'notes' => null,
                ]],
            ],
        ];
        $stockMovementCount = DB::table('stock_movements')->count();
        $creditNoteCount = DB::table('sales_credit_notes')->count();
        $sync = app(PosOfflineReturnSyncService::class);
        $first = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);
        $retry = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);

        $this->assertSame($first['transaction_uuid'], $retry['transaction_uuid']);
        $this->assertSame('posted', $first['result']['refund_status']);
        $this->assertCount(2, $first['result']['refund_numbers']);
        $refunds = PaymentRefund::query()->whereIn('payment_id', $payments->modelKeys())->orderBy('payment_id')->get();
        $this->assertSame(['60.0000', '40.0000'], $refunds->pluck('amount')->all());
        $this->assertSame($payments->modelKeys(), $refunds->pluck('payment_id')->all());
        $this->assertSame([(int) $wallet->id, (int) $wallet->id], $refunds->pluck('payment_method_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame($stockMovementCount + 1, DB::table('stock_movements')->count());
        $this->assertSame($creditNoteCount + 1, DB::table('sales_credit_notes')->count());
        $this->assertDatabaseCount('sales_returns', 1);
        $this->assertDatabaseCount('pos_transactions', 2);
        $this->assertDatabaseHas('sales_returns', [
            'uuid' => $first['result']['return_uuid'],
            'notes' => 'one of the original units',
        ]);
    }

    public function test_unique_constraint_failure_without_pos_transaction_rethrows_original_exception(): void
    {
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $this->payload(),
        );
        $invoice = $sale->salesInvoice;
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];
        $clientTransactionId = (string) Str::uuid7();
        $queryException = new QueryException(
            DB::connection()->getName(),
            'insert into sales_returns (return_number) values (?)',
            ['duplicate'],
            new \PDOException('Duplicate entry for key sales_returns.return_number', 23000),
        );

        $this->mock(SalesReturnService::class, function ($mock) use ($queryException): void {
            $mock->shouldReceive('create')->once()->andThrow($queryException);
        });
        request()->setMethod('POST');

        try {
            app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, $clientTransactionId, [
                'sales_invoice_id' => (int) $invoice->id,
                'payment_id' => (int) Payment::query()->where('pos_transaction_id', $sale->id)->value('id'),
                'reason' => 'Regression test',
                'items' => [[
                    'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'],
                    'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                    'quantity' => '1',
                    'disposition' => 'restock',
                ]],
            ]);
            $this->fail('A unique constraint failure without a completed POS transaction must not become a missing replay.');
        } catch (QueryException $exception) {
            $this->assertSame($queryException, $exception);
        }

        $this->assertDatabaseMissing('pos_transactions', ['client_transaction_id' => $clientTransactionId]);
        $this->assertDatabaseCount('sales_returns', 0);
    }

    public function test_online_pos_return_does_not_reuse_unique_sale_document_links(): void
    {
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $this->payload(),
        );
        $invoice = $sale->salesInvoice;
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];
        $clientTransactionId = (string) Str::uuid7();
        request()->setMethod('POST');

        $result = app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, $clientTransactionId, [
            'sales_invoice_id' => (int) $invoice->id,
            'payment_id' => (int) Payment::query()->where('pos_transaction_id', $sale->id)->value('id'),
            'reason' => 'Regression test',
            'items' => [[
                'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'],
                'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                'quantity' => '1',
                'disposition' => 'restock',
            ]],
        ]);
        $returnTransaction = PosTransaction::query()->where('client_transaction_id', $clientTransactionId)->firstOrFail();

        $this->assertSame('completed', $result['status']);
        $this->assertSame('posted', $result['result']['return_status']);
        $this->assertSame('posted', $result['result']['refund_status']);
        $this->assertSame((int) $sale->id, (int) $returnTransaction->source_pos_transaction_id);
        $this->assertNotNull($returnTransaction->sales_return_id);
        $this->assertNotNull($returnTransaction->sales_credit_note_id);
        $this->assertNull($returnTransaction->sales_order_id);
        $this->assertNull($returnTransaction->sales_invoice_id);
    }

    public function test_another_cashier_refunds_a_closed_shift_sale_from_the_current_drawer(): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $invoice = $sale->salesInvoice;
        $payment = Payment::where('pos_transaction_id', $sale->id)->firstOrFail();
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];
        $originalPayment = $payment->toArray();
        $shifts = app(PosShiftService::class);
        $closed = $shifts->close($this->actor, (int) $this->shift->id, ['counted_cash' => '100', 'tender_counts' => [$this->method->id => '100']], (string) Str::uuid7());
        $closingSnapshot = $closed->only(['expected_cash', 'counted_cash', 'cash_difference']);

        $cashier = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $cashier->locations()->attach($this->branch);
        $cashier->givePermissionTo([...PosPermissions::all(), ...PaymentsPermissions::all(), ...TreasuryPermissions::all(), ...SalesPermissions::all(), ...InventoryPermissions::all()]);
        $drawer = TreasuryAccount::factory()->create(['location_id' => $this->branch->id, 'created_by' => $cashier->id]);
        $treasury = app(TreasuryService::class);
        $opening = $treasury->createDraft($cashier, ['type' => 'opening_balance', 'account_id' => $drawer->id, 'amount' => '100', 'effective_date' => today()->toDateString(), 'reason' => 'Test drawer opening'], (string) Str::uuid7());
        $treasury->post($cashier, $opening);
        $devices = app(PosDeviceManagement::class);
        $device = $devices->register($cashier, ['name' => 'New return device', 'location_id' => $this->branch->id]);
        $devices->configurePaymentMethod($cashier, $device, (int) $this->method->id, (int) $drawer->id);
        $shift = $shifts->open($cashier, (int) $device->id, (int) $drawer->id, '100', (string) Str::uuid7());
        $this->actingAs($cashier);
        request()->setMethod('POST');
        $key = (string) Str::uuid7();
        $data = ['sales_invoice_id' => $invoice->id, 'payment_id' => $payment->id, 'reason' => 'Returned today', 'items' => [[
            'sales_delivery_item_id' => $source['sales_delivery_item_id'], 'sales_invoice_item_id' => $source['sales_invoice_item_id'], 'quantity' => '1', 'disposition' => 'restock',
        ]]];
        $service = app(PosSalesReturnService::class);
        $result = $service->complete($cashier, (int) $shift->id, $key, $data);
        $this->assertSame($result, $service->complete($cashier, (int) $shift->id, $key, $data));
        $this->assertSame('posted', $result['result']['refund_status']);
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'pos_session_id' => $this->shift->id, 'execution_pos_session_id' => $shift->id, 'created_by' => $cashier->id, 'treasury_account_id' => $drawer->id]);
        $this->assertSame('0.0000', $treasury->balance($cashier, $drawer));
        $this->assertSame('100.0000', $treasury->balance($cashier, $this->cash));
        $this->assertSame('0.0000', $shifts->expectedClosingCash($cashier, (int) $shift->id));
        $this->assertSame($closingSnapshot, $this->shift->fresh()->only(['expected_cash', 'counted_cash', 'cash_difference']));
        $this->assertSame($originalPayment, $payment->fresh()->toArray());
        try {
            $service->complete($cashier, (int) $shift->id, (string) Str::uuid7(), $data);
            $this->fail('A second return of the same item was accepted.');
        } catch (\Throwable $exception) {
            $this->assertTrue($exception instanceof HttpException || $exception instanceof ValidationException || $exception instanceof ModelNotFoundException, get_class($exception).': '.$exception->getMessage());
        }
        $otherBranch = Location::create(['name' => 'Other branch', 'type' => 'branch', 'is_active' => true]);
        $outsider = User::factory()->create(['is_active' => true]);
        $outsider->locations()->attach($otherBranch);
        $this->assertThrows(fn () => $service->complete($outsider, (int) $shift->id, (string) Str::uuid7(), $data), HttpException::class);
        $this->assertDatabaseCount('payment_refunds', 1);
    }

    #[TestWith([null, '0', null, '0', '2500.0000', '2500.0000'])]
    #[TestWith(['fixed', '500', null, '0', '2000.0000', '2000.0000'])]
    #[TestWith([null, '0', 'fixed', '100', '2500.0000', '2600.0000'])]
    #[TestWith([null, '0', 'percentage', '4', '2500.0000', '2600.0000'])]
    #[TestWith(['fixed', '500', 'percentage', '4', '2000.0000', '2080.0000'])]
    public function test_cashier_return_refunds_invoice_base_across_discount_and_surcharge_snapshots(
        ?string $discountType,
        string $discountValue,
        ?string $surchargeType,
        string $surchargeValue,
        string $expectedRefund,
        string $expectedPaymentAmount,
    ): void {
        app(PosShiftService::class)->close($this->actor, (int) $this->shift->id, ['counted_cash' => '0', 'tender_counts' => []], (string) Str::uuid7());
        $cashier = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $cashier->locations()->attach($this->branch);
        $cashier->givePermissionTo([
            ...PosPermissions::all(),
            SalesPermissions::INVOICES_VIEW,
            SalesPermissions::RETURNS_VIEW,
            SalesPermissions::RETURNS_CREATE,
            SalesPermissions::RETURNS_APPROVE,
            SalesPermissions::RETURNS_APPROVE_OWN,
            SalesPermissions::RETURNS_POST,
            SalesPermissions::CREDITS_VIEW,
            SalesPermissions::CREDITS_CREATE,
            SalesPermissions::CREDITS_POST,
            PaymentsPermissions::VIEW,
            PaymentsPermissions::ALLOCATIONS_RELEASE,
            PaymentsPermissions::REFUNDS_CREATE,
            PaymentsPermissions::REFUNDS_POST,
            InventoryPermissions::POST,
        ]);
        setPermissionsTeamId($this->branch->id);
        $this->actingAs($cashier);

        $device = app(PosDeviceManagement::class)->register($cashier, [
            'name' => 'Return cashier register',
            'location_id' => (int) $this->branch->id,
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $cashier,
            $device,
            (int) $this->method->id,
            (int) $this->cash->id,
        );
        $shift = app(PosShiftService::class)->open(
            $cashier,
            (int) $device->id,
            (int) $this->cash->id,
            '0',
            (string) Str::uuid7(),
        );

        $this->variant->product()->update(['sale_price' => '2500']);
        $method = $this->method;
        if ($surchargeType !== null) {
            $method = PaymentMethod::factory()->create([
                'name' => 'Vodafone Cash',
                'type' => 'wallet',
                'requires_reference' => true,
                'available_in_pos' => true,
                'surcharge_enabled' => true,
                'surcharge_type' => $surchargeType,
                'surcharge_value' => $surchargeValue,
            ]);
            app(PosDeviceManagement::class)->configurePaymentMethod($cashier, $device, (int) $method->id, null);
        }

        $baseAmount = $expectedRefund;
        $externalReference = $surchargeType === null ? '' : 'VODAFONE-RETURN-'.strtoupper($surchargeType);
        $payload = $this->payload();
        $payload['manual_discount_type'] = $discountType;
        $payload['manual_discount_value'] = $discountValue;
        $payload['tenders'] = [[
            'payment_method_id' => (int) $method->id,
            'amount' => $baseAmount,
            'external_reference' => $externalReference,
        ]];
        $payload['cash_received'] = $method->type === 'cash' ? $baseAmount : '0';
        $sale = app(PosCheckoutService::class)->checkout($cashier, (int) $shift->id, (string) Str::uuid7(), $payload);
        $invoice = $sale->salesInvoice;
        $payment = Payment::query()->where('pos_transaction_id', $sale->id)->sole();
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];

        $this->assertFalse($cashier->isGlobalSuperAdmin());
        $this->assertFalse($cashier->can(SalesPermissions::INVOICES_CREATE));
        $this->assertFalse($cashier->can(PaymentsPermissions::CREATE));
        $this->assertFalse($cashier->can(PaymentsPermissions::POST));
        $this->assertFalse($cashier->can(TreasuryPermissions::POST));
        $this->assertSame($expectedRefund, $invoice->total_amount);
        $this->assertSame($baseAmount, $payment->base_amount);
        $this->assertSame($expectedPaymentAmount, $payment->amount);

        $stockMovementsBeforeReturn = DB::table('stock_movements')->count();
        $returnPage = Livewire::test(PosReturns::class)
            ->assertOk()
            ->call('selectInvoice', (int) $invoice->id)
            ->call('openReturnModal')
            ->set('posReturnLines.'.$source['sales_delivery_item_id'].'.selected', true)
            ->set('posReturnReason', 'Customer return');
        $idempotencyKey = $returnPage->instance()->posReturnIdempotencyKey;
        $returnData = [
            'sales_invoice_id' => (int) $invoice->id,
            'refund_payment_method_id' => (int) $method->id,
            'external_reference' => $externalReference,
            'reason' => 'Customer return',
            'items' => [[
                'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'],
                'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                'quantity' => '1',
                'disposition' => 'restock',
                'notes' => null,
            ]],
        ];
        if ($externalReference !== '') {
            $returnPage->set('posRefundExternalReference', $externalReference);
        }
        $returnPage->call('submitPosReturn')
            ->assertHasNoErrors()
            ->assertNotified(__('pos.invoice_search.return_saved'))
            ->assertDispatched('pos-return-stock-updated')
            ->assertSet('showReturnModal', false);

        $returnReceipt = $returnPage->instance()->posReturnReceipt;
        $this->assertSame('posted', $returnReceipt['return_status']);
        $this->assertSame('posted', $returnReceipt['refund_status']);
        $this->assertSame($expectedRefund, $returnReceipt['refund_amount']);
        $this->assertSame('full', app(PosInvoiceSearch::class)->find($cashier, (int) $invoice->id)['return_status']);
        $this->assertSame('0.0000', app(PosInvoiceSearch::class)
            ->find($cashier, (int) $invoice->id)['items'][0]['remaining_quantity']);
        $this->assertSame('10.0000', StockBalance::query()
            ->where('variant_id', $this->variant->id)
            ->where('location_id', $this->branch->id)
            ->value('quantity_on_hand'));

        request()->setMethod('POST');
        $replay = app(PosSalesReturnService::class)->complete($cashier, (int) $shift->id, $idempotencyKey, $returnData);
        $this->assertSame($returnReceipt['return_uuid'], $replay['result']['return_uuid']);
        $this->assertDatabaseCount('sales_returns', 1);
        $this->assertDatabaseCount('sales_credit_notes', 1);
        $this->assertDatabaseCount('payment_refunds', 1);
        $this->assertSame($stockMovementsBeforeReturn + 1, DB::table('stock_movements')->count());
    }

    public function test_pos_return_button_and_modal_do_not_require_sales_permissions(): void
    {
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $this->payload(),
        );
        $this->actor->revokePermissionTo(SalesPermissions::all());

        Livewire::test(PosReturns::class)
            ->call('selectInvoice', (int) $sale->sales_invoice_id)
            ->assertSee(__('pos.invoice_search.return_products'))
            ->call('openReturnModal')
            ->assertSet('showReturnModal', true);

        $this->assertDatabaseCount('sales_returns', 0);
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    public function test_cashier_can_create_only_the_bound_pos_return_without_sales_permissions(): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $invoice = $sale->salesInvoice;
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];
        $data = [
            'sales_order_id' => (int) $sale->sales_order_id,
            'sales_invoice_id' => (int) $invoice->id,
            'return_date' => today()->toDateString(),
            'reason' => 'Customer return',
            'items' => [[
                'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'],
                'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                'quantity' => '1', 'disposition' => 'restock', 'notes' => null,
            ]],
        ];
        $this->actor->revokePermissionTo(SalesPermissions::all());
        $submissionId = (string) Str::uuid7();

        DB::transaction(function () use ($data, $submissionId): void {
            $context = PosReturnContext::forReturn($this->actor, (int) $this->shift->id, $submissionId, $data);
            try {
                app(SalesReturnService::class)->create($this->actor, $data + ['notes' => 'changed'], $submissionId, $context);
                $this->fail('A context must not authorize a different return.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('pos_context', $exception->errors());
            }
            DB::table('pos_sessions')->where('id', $this->shift->id)->update(['closing_started_at' => now()]);
            try {
                app(SalesReturnService::class)->create($this->actor, $data, $submissionId, $context);
                $this->fail('A context must not authorize a return after the shift starts closing.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('pos_context', $exception->errors());
            }
            DB::table('pos_sessions')->where('id', $this->shift->id)->update(['closing_started_at' => null]);
            $return = app(SalesReturnService::class)->create($this->actor, $data, $submissionId, $context);
            $this->assertSame('draft', $return->status);
        });

        try {
            app(SalesReturnService::class)->create($this->actor, $data, (string) Str::uuid7());
            $this->fail('ERP return creation must still require Sales permissions.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseCount('sales_returns', 1);
    }

    public function test_pos_return_approval_rejects_mismatched_context_and_preserves_erp_permissions(): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$sale->salesInvoice]))[$sale->sales_invoice_id][0];
        $data = ['sales_order_id' => (int) $sale->sales_order_id, 'sales_invoice_id' => (int) $sale->sales_invoice_id,
            'return_date' => today()->toDateString(), 'reason' => 'Customer return', 'items' => [[
                'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'], 'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                'quantity' => '1', 'disposition' => 'restock', 'notes' => null,
            ]]];
        $this->actor->revokePermissionTo(SalesPermissions::all());
        DB::transaction(function () use ($data): void {
            $identity = (string) Str::uuid7();
            $context = PosReturnContext::forReturn($this->actor, (int) $this->shift->id, $identity, $data);
            $different = PosReturnContext::forReturn($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $data);
            $return = app(SalesReturnService::class)->create($this->actor, $data, $identity, $context);
            $revision = app(SalesReturnService::class)->revision($return);
            try {
                PosReturnContext::forReturn($this->actor, (int) $this->shift->id, $identity, $data);
                $this->fail('A new context must not attach to an existing return.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('pos_context', $exception->errors());
            }
            try {
                app(SalesReturnApprovalService::class)->approve($this->actor, $return, $revision, $different);
                $this->fail('A different return context must not authorize approval.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('pos_context', $exception->errors());
            }
            try {
                app(SalesReturnApprovalService::class)->approve($this->actor, $return, $revision);
                $this->fail('ERP approval must require Sales permissions.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->actor->revokePermissionTo(PosPermissions::RETURNS);
            try {
                app(SalesReturnApprovalService::class)->approve($this->actor, $return, $revision, $context);
                $this->fail('A cashier without POS return permission must not approve.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertDatabaseHas('sales_returns', ['id' => $return->id, 'status' => 'draft']);
            $this->assertDatabaseCount('sales_return_quantity_claims', 0);
        });
    }

    #[TestWith(['restock', '10.0000', '200.0000'])]
    #[TestWith(['damaged', '9.0000', '180.0000'])]
    #[TestWith(['scrap', '9.0000', '180.0000'])]
    public function test_restricted_cashier_posts_prior_shift_return_inventory_and_credit(string $disposition, string $quantity, string $value): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $invoice = $sale->salesInvoice;
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];
        app(PosShiftService::class)->close($this->actor, (int) $this->shift->id, [
            'counted_cash' => '100', 'tender_counts' => [$this->method->id => '100'],
        ], (string) Str::uuid7());

        $cashier = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $cashier->locations()->attach($this->branch);
        $cashier->givePermissionTo([PosPermissions::VIEW, PosPermissions::RETURNS, PosPermissions::SHIFTS_OPEN]);
        $this->actingAs($cashier);
        $shift = app(PosShiftService::class)->open($cashier, (int) $this->shift->pos_device_id, (int) $this->cash->id, '100', (string) Str::uuid7());
        $this->assertFalse($cashier->can(SalesPermissions::RETURNS_POST));
        $this->assertFalse($cashier->can(InventoryPermissions::POST));
        $this->assertFalse($cashier->can(PaymentsPermissions::REFUNDS_POST));
        request()->setMethod('POST');
        $result = app(PosSalesReturnService::class)->complete($cashier, (int) $shift->id, (string) Str::uuid7(), [
            'sales_invoice_id' => (int) $invoice->id, 'payment_id' => (int) Payment::where('pos_transaction_id', $sale->id)->value('id'), 'reason' => 'Customer return',
            'items' => [[
                'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'],
                'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                'quantity' => '1', 'disposition' => $disposition, 'notes' => null,
            ]],
        ]);

        $return = SalesReturn::where('uuid', $result['result']['return_uuid'])->firstOrFail();
        $this->assertSame('posted', $return->status);
        $this->assertSame((int) $cashier->id, (int) $return->approved_by);
        $this->assertSame((int) $cashier->id, (int) $return->posted_by);
        $this->assertDatabaseHas('sales_credit_notes', ['sales_return_id' => $return->id, 'sales_invoice_id' => $invoice->id, 'status' => 'posted', 'total_amount' => '100.0000']);
        $this->assertDatabaseHas('sales_return_cost_allocations', ['sales_return_id' => $return->id, 'disposition' => $disposition, 'quantity' => '1.0000', 'original_cost' => '20.0000']);
        $this->assertDatabaseHas('stock_balances', ['variant_id' => $this->variant->id, 'location_id' => $this->branch->id, 'quantity_on_hand' => $quantity]);
        $this->assertDatabaseHas('inventory_cost_states', ['variant_id' => $this->variant->id, 'location_id' => $this->branch->id, 'on_hand_qty' => $quantity, 'total_value' => $value]);
        $this->assertSame('posted', $result['result']['refund_status']);
        $this->assertDatabaseCount('payment_refunds', 1);
        if ($disposition === 'restock') {
            $allocation = $return->costAllocations()->firstOrFail();
            $this->assertDatabaseHas('inventory_cost_entries', ['stock_movement_id' => $allocation->stock_movement_id, 'entry_type' => 'reversal', 'total_cost' => '20.0000']);
        } elseif ($disposition === 'damaged') {
            $this->assertDatabaseHas('quarantine_receipts', ['return_cost_allocation_id' => $return->costAllocations()->firstOrFail()->id, 'original_cost' => '20.0000']);
        } else {
            $this->assertDatabaseHas('sales_return_scrap_receipts', ['return_cost_allocation_id' => $return->costAllocations()->firstOrFail()->id, 'operational_loss_value' => '20.0000']);
        }
    }

    public function test_pos_return_rolls_back_posting_when_refund_cannot_start(): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$sale->salesInvoice]))[$sale->sales_invoice_id][0];
        $before = $this->snapshot();
        request()->setMethod('POST');

        try {
            app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, (string) Str::uuid7(), [
                'sales_invoice_id' => (int) $sale->sales_invoice_id, 'reason' => 'Customer return', 'items' => [[
                    'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'], 'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                    'quantity' => '1', 'disposition' => 'restock', 'notes' => null,
                ]],
            ]);
            $this->fail('A refund requiring a payment must fail atomically.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_id', $exception->errors());
        }

        $this->assertDatabaseCount('sales_returns', 0);
        $this->assertDatabaseCount('sales_credit_notes', 0);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_pos_return_with_no_erp_permissions_posts_refund_through_livewire(): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $invoice = $sale->salesInvoice;
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];
        $payment = Payment::where('pos_transaction_id', $sale->id)->sole();
        $this->actor->revokePermissionTo([...SalesPermissions::all(), ...InventoryPermissions::all(), ...TreasuryPermissions::all(), ...PurchasingPermissions::all(), ...PaymentsPermissions::all()]);
        $this->assertTrue($this->actor->can(PosPermissions::RETURNS));
        $this->assertFalse($this->actor->can(PaymentsPermissions::REFUNDS_CREATE));
        $this->assertFalse($this->actor->can(PaymentsPermissions::REFUNDS_POST));
        $this->assertFalse($this->actor->can(SalesPermissions::CREDITS_VIEW));
        $page = Livewire::test(PosReturns::class)
            ->call('selectInvoice', (int) $invoice->id)
            ->call('openReturnModal')
            ->set('posReturnLines.'.$source['sales_delivery_item_id'].'.selected', true)
            ->set('posReturnLines.'.$source['sales_delivery_item_id'].'.disposition', 'restock')
            ->set('posReturnReason', 'Customer return')
            ->set('posRefundPaymentId', (int) $this->method->id)
            ->call('submitPosReturn')
            ->assertHasNoErrors()
            ->assertNotified(__('pos.invoice_search.return_saved'))
            ->assertSet('showReturnModal', false);

        $return = SalesReturn::where('uuid', $page->instance()->posReturnReceipt['return_uuid'])->firstOrFail();
        $this->assertSame('posted', $return->status);
        $this->assertDatabaseHas('sales_credit_notes', ['sales_return_id' => $return->id, 'status' => 'posted', 'total_amount' => '100.0000']);
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'status' => 'posted', 'amount' => '100.0000', 'treasury_account_id' => $this->cash->id]);
        $refund = PaymentRefund::where('payment_id', $payment->id)->sole();
        $this->assertDatabaseHas('treasury_operations', ['id' => $refund->treasury_operation_id, 'type' => 'cash_withdrawal', 'account_id' => $this->cash->id, 'status' => 'posted', 'amount' => '100.0000']);
        $this->assertDatabaseHas('treasury_entries', ['operation_id' => $refund->treasury_operation_id, 'account_id' => $this->cash->id, 'direction' => 'out', 'amount' => '100.0000']);
        $this->assertSame('0.0000', app(PosShiftService::class)->expectedClosingCash($this->actor, (int) $this->shift->id));
        $this->assertDatabaseHas('stock_balances', ['variant_id' => $this->variant->id, 'location_id' => $this->branch->id, 'quantity_on_hand' => '10.0000']);
        $this->assertDatabaseHas('sales_return_cost_allocations', ['sales_return_id' => $return->id, 'original_cost' => '20.0000']);
    }

    public function test_pos_refund_ledger_failure_rolls_back_entire_return_and_retry_succeeds(): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $payment = Payment::where('pos_transaction_id', $sale->id)->sole();
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$sale->salesInvoice]))[$sale->sales_invoice_id][0];
        $this->actor->revokePermissionTo([...SalesPermissions::all(), ...InventoryPermissions::all(), ...TreasuryPermissions::all(), ...PurchasingPermissions::all(), ...PaymentsPermissions::all()]);
        $data = ['sales_invoice_id' => (int) $sale->sales_invoice_id, 'payment_id' => (int) $payment->id, 'reason' => 'Customer return', 'items' => [[
            'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'], 'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
            'quantity' => '1', 'disposition' => 'restock', 'notes' => null,
        ]]];
        $before = $this->snapshot();
        $key = (string) Str::uuid7();
        $event = 'eloquent.created: '.TreasuryEntry::class;
        Event::listen($event, fn () => throw ValidationException::withMessages(['refund' => 'Ledger failure']));
        request()->setMethod('POST');
        try {
            $this->assertThrows(fn () => app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, $key, $data), ValidationException::class);
        } finally {
            Event::forget($event);
        }
        $this->assertDatabaseCount('sales_returns', 0);
        $this->assertDatabaseCount('sales_credit_notes', 0);
        $this->assertDatabaseCount('payment_refunds', 0);
        $this->assertSame($before, $this->snapshot());

        $result = app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, $key, $data);
        $this->assertSame('posted', $result['result']['refund_status']);
        $this->assertDatabaseCount('payment_refunds', 1);
    }

    public function test_restricted_cashier_posts_accountless_pos_refund_without_treasury_movement(): void
    {
        $method = PaymentMethod::factory()->create(['type' => 'wallet', 'requires_reference' => true, 'available_in_pos' => true]);
        app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $method->id, null);
        $payload = $this->payload();
        $payload['tenders'] = [['payment_method_id' => (int) $method->id, 'amount' => '100', 'external_reference' => 'WALLET-SALE']];
        $payload['cash_received'] = '0';
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $payload);
        $payment = Payment::where('pos_transaction_id', $sale->id)->sole();
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$sale->salesInvoice]))[$sale->sales_invoice_id][0];
        $operationsBefore = DB::table('treasury_operations')->count();
        $this->actor->revokePermissionTo([...SalesPermissions::all(), ...InventoryPermissions::all(), ...TreasuryPermissions::all(), ...PurchasingPermissions::all(), ...PaymentsPermissions::all()]);
        request()->setMethod('POST');

        $result = app(PosSalesReturnService::class)->complete($this->actor, (int) $this->shift->id, (string) Str::uuid7(), [
            'sales_invoice_id' => (int) $sale->sales_invoice_id, 'payment_id' => (int) $payment->id,
            'external_reference' => 'WALLET-REFUND', 'reason' => 'Customer return', 'items' => [[
                'sales_delivery_item_id' => (int) $source['sales_delivery_item_id'], 'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
                'quantity' => '1', 'disposition' => 'restock', 'notes' => null,
            ]],
        ]);

        $this->assertSame('posted', $result['result']['refund_status']);
        $this->assertDatabaseHas('payment_refunds', ['payment_id' => $payment->id, 'status' => 'posted', 'amount' => '100.0000',
            'treasury_account_id' => null, 'treasury_operation_id' => null]);
        $this->assertSame($operationsBefore, DB::table('treasury_operations')->count());
        $this->assertSame('0.0000', app(PosShiftService::class)->expectedClosingCash($this->actor, (int) $this->shift->id));
    }

    public function test_pos_refund_rejects_forgery_wrong_branch_drawer_amount_and_duplicate(): void
    {
        $sale = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $this->payload());
        $invoice = $sale->salesInvoice;
        $payment = Payment::where('pos_transaction_id', $sale->id)->sole();
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];
        $this->actor->revokePermissionTo([...SalesPermissions::all(), ...InventoryPermissions::all(), ...TreasuryPermissions::all(), ...PurchasingPermissions::all(), ...PaymentsPermissions::all()]);
        $key = (string) Str::uuid7();
        $item = ['sales_delivery_item_id' => (int) $source['sales_delivery_item_id'], 'sales_invoice_item_id' => (int) $source['sales_invoice_item_id'],
            'quantity' => '1.0000', 'disposition' => 'restock', 'notes' => null];
        $returnData = ['sales_order_id' => (int) $sale->sales_order_id, 'sales_invoice_id' => (int) $invoice->id,
            'return_date' => today()->toDateString(), 'reason' => 'Customer return', 'items' => [$item]];
        $context = DB::transaction(fn () => PosReturnContext::forReturn($this->actor, (int) $this->shift->id, $key, $returnData));
        $requestData = ['sales_invoice_id' => (int) $invoice->id, 'payment_id' => (int) $payment->id, 'reason' => 'Customer return', 'items' => [$item]];
        request()->setMethod('POST');
        $service = app(PosSalesReturnService::class);
        $result = $service->complete($this->actor, (int) $this->shift->id, $key, $requestData);
        $return = SalesReturn::where('uuid', $result['result']['return_uuid'])->firstOrFail();
        $credit = $return->creditNotes()->sole();
        $refund = PaymentRefund::where('payment_id', $payment->id)->sole();
        $before = $this->snapshot();

        $this->assertThrows(fn () => $context->validateRefund($this->actor, $payment, $credit, '101.0000', $refund->idempotency_key), ValidationException::class);
        $this->assertThrows(fn () => $context->validateRefund($this->actor, $payment, $credit, '100.0000', (string) Str::uuid7()), ValidationException::class);
        $other = User::factory()->create(['is_active' => true]);
        $this->assertThrows(fn () => $context->validateRefund($other, $payment, $credit, '100.0000', $refund->idempotency_key), HttpException::class);
        $otherBranch = Location::create(['name' => 'Other refund branch', 'type' => 'branch', 'is_active' => true]);
        setPermissionsTeamId($otherBranch->id);
        try {
            $this->assertThrows(fn () => $context->validateRefund($this->actor, $payment, $credit, '100.0000', $refund->idempotency_key), HttpException::class);
        } finally {
            setPermissionsTeamId($this->branch->id);
        }
        $wrongDrawer = TreasuryAccount::factory()->create(['location_id' => $this->branch->id, 'created_by' => $this->actor->id]);
        DB::table('pos_sessions')->where('id', $this->shift->id)->update(['cash_treasury_account_id' => $wrongDrawer->id]);
        try {
            $this->assertThrows(fn () => $context->validateRefund($this->actor, $payment, $credit, '100.0000', $refund->idempotency_key), ValidationException::class);
        } finally {
            DB::table('pos_sessions')->where('id', $this->shift->id)->update(['cash_treasury_account_id' => $this->cash->id]);
        }
        $this->assertThrows(fn () => app(TreasuryService::class)->disbursePosRefund($this->actor, $refund, $context), HttpException::class);
        $this->assertThrows(fn () => app(TreasuryService::class)->createDraft($this->actor, ['type' => 'cash_withdrawal', 'account_id' => $this->cash->id,
            'amount' => '1', 'currency' => 'EGP', 'effective_date' => today()->toDateString(), 'source_type' => 'external_other', 'reason' => 'Unrelated withdrawal'], (string) Str::uuid7()), HttpException::class);
        $this->assertSame($result, $service->complete($this->actor, (int) $this->shift->id, $key, $requestData));
        try {
            $service->complete($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $requestData);
            $this->fail('A second refund for the returned item must be rejected.');
        } catch (ValidationException|HttpException|ModelNotFoundException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('payment_refunds', 1);
    }

    public function test_return_permission_failure_notifies_cashier_without_creating_records(): void
    {
        $sale = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            (string) Str::uuid7(),
            $this->payload(),
        );
        $invoice = $sale->salesInvoice;
        $source = app(PosOfflineReturnSources::class)->forInvoices(collect([$invoice]))[$invoice->id][0];
        $payment = Payment::query()->where('pos_transaction_id', $sale->id)->sole();
        $returnPage = Livewire::test(PosReturns::class)
            ->call('selectInvoice', (int) $invoice->id)
            ->call('openReturnModal')
            ->set('posReturnLines.'.$source['sales_delivery_item_id'].'.selected', true)
            ->set('posReturnReason', 'Customer return')
            ->set('posRefundPaymentId', (int) $payment->id);

        $this->actor->revokePermissionTo(PosPermissions::RETURNS);

        $returnPage->call('submitPosReturn')
            ->assertNotified(Notification::make()
                ->title(__('pos.invoice_search.return_failed'))
                ->body(__('pos.invoice_search.return_unauthorized'))
                ->danger())
            ->assertSet('showReturnModal', true);
        $this->assertDatabaseCount('sales_returns', 0);
        $this->assertDatabaseCount('sales_credit_notes', 0);
        $this->assertDatabaseCount('payment_refunds', 0);
    }

    public function test_offline_catalog_variant_query_growth_and_payload_are_measured(): void
    {
        $this->variant->product()->update([
            'name' => 'Z Catalog Existing',
            'has_fixed_selling_price' => true,
            'sale_price' => '100.0000',
        ]);
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $sql = strtolower(preg_replace('/[`"\[\]]/', '', trim($query->sql)));
            $sql = preg_replace('/\s+/', ' ', $sql);
            $sql = preg_replace('/\bin \(\d+(?:,\s*\d+)*\)/', 'in (?)', $sql);
            $queries[] = [
                'fingerprint' => hash('sha256', $sql),
                'sql' => $sql,
                'time_ms' => $query->time,
            ];
        });

        $catalogService = app(PosTerminalCatalog::class);
        $measureCatalog = function (Closure $generateCatalog) use (&$queries): array {
            $queries = [];
            memory_reset_peak_usage();
            $startingMemory = memory_get_usage(true);
            $startedAt = hrtime(true);
            $catalog = $generateCatalog();
            $wallTimeMs = (hrtime(true) - $startedAt) / 1_000_000;
            $peakMemory = memory_get_peak_usage(true);
            $variantQueries = array_values(array_filter($queries, static fn (array $query): bool => str_contains($query['sql'], 'from product_variants where product_variants.id = ')
                || str_contains($query['sql'], 'from product_variants where product_variants.id in (')));
            $productQueries = array_values(array_filter($queries, static fn (array $query): bool => str_contains($query['sql'], 'from products where products.id in (')));
            $variantFingerprints = array_count_values(array_column($variantQueries, 'fingerprint'));
            $productFingerprints = array_count_values(array_column($productQueries, 'fingerprint'));
            $repeatedExecutions = static fn (array $fingerprints): int => array_sum(array_map(
                static fn (int $count): int => max(0, $count - 1),
                $fingerprints,
            ));

            return [
                'payload' => $catalog,
                'product_count' => count($catalog['items']),
                'variant_count' => array_sum(array_map(
                    static fn (array $product): int => count($product['variants']),
                    $catalog['items'],
                )),
                'query_count' => count($queries),
                'variant_lookup_queries' => count($variantQueries),
                'product_eager_queries' => count($productQueries),
                'repeated_variant_queries' => $repeatedExecutions($variantFingerprints),
                'repeated_product_queries' => $repeatedExecutions($productFingerprints),
                'sql_time_ms' => array_sum(array_column($queries, 'time_ms')),
                'wall_time_ms' => $wallTimeMs,
                'peak_memory_bytes' => $peakMemory,
                'peak_memory_delta_bytes' => max(0, $peakMemory - $startingMemory),
                'payload_sha256' => hash('sha256', json_encode($catalog, JSON_THROW_ON_ERROR)),
                'variant_fingerprints' => array_keys($variantFingerprints),
                'product_fingerprints' => array_keys($productFingerprints),
            ];
        };
        $runThreeMeasurements = fn (Closure $generateCatalog): array => array_map(
            fn (int $measurement): array => $measureCatalog($generateCatalog),
            range(1, 3),
        );
        $generateCurrentCatalog = fn (): array => $catalogService->offlineCatalogPage($this->actor, (int) $this->branch->id, 1);
        $queryProductPageMethod = new \ReflectionMethod($catalogService, 'queryProductPage');
        $queryProductPageMethod->setAccessible(true);
        $eligibleTaxIdsMethod = new \ReflectionMethod($catalogService, 'eligibleTaxIds');
        $eligibleTaxIdsMethod->setAccessible(true);
        $generateLegacyCatalog = function () use ($catalogService, $queryProductPageMethod, $eligibleTaxIdsMethod): array {
            app(PosAccess::class)->authorize($this->actor, PosPermissions::CHECKOUT, (int) $this->branch->id);
            $legacyCatalog = $queryProductPageMethod->invoke($catalogService, (int) $this->branch->id, [
                'search' => '',
                'category_id' => null,
                'brand_id' => null,
                'size_id' => null,
                'color_id' => null,
            ], 1, 50, false);
            $taxIdsByProduct = $eligibleTaxIdsMethod->invoke($catalogService, array_column($legacyCatalog['items'], 'id'));

            foreach ($legacyCatalog['items'] as &$product) {
                foreach ($product['variants'] as &$variant) {
                    $model = ProductVariant::with('product')->findOrFail($variant['id']);
                    $details = app(SalesLinePricing::class)->line($model, [
                        'quantity' => '1.0000',
                        'tax_ids' => $taxIdsByProduct[$product['id']] ?? [],
                    ]);
                    $variant['price'] = app(PurchaseOrderCalculator::class)->decimal($details['unit_price'], 'catalog.price');
                    $variant['taxes'] = array_map(fn (array $tax): array => [
                        'id' => (int) $tax['id'],
                        'type' => $tax['type'],
                        'price_inclusion' => $tax['price_inclusion'],
                        'rate' => app(PurchaseOrderCalculator::class)->decimal($tax['rate'], 'catalog.tax'),
                    ], $details['commercial_snapshot']['taxes']);
                }
                unset($variant);
            }
            unset($product);

            return $legacyCatalog;
        };
        $smallCatalogRuns = $runThreeMeasurements($generateCurrentCatalog);
        $smallLegacyRuns = $runThreeMeasurements($generateLegacyCatalog);

        $categoryId = (int) $this->variant->product->category_id;
        $alpha = Product::factory()->create([
            'name' => 'A Catalog',
            'category_id' => $categoryId,
            'status' => 'active',
            'is_active' => true,
            'has_fixed_selling_price' => true,
            'sale_price' => '25.0000',
        ]);
        $alphaFirstVariant = ProductVariant::factory()->create([
            'product_id' => $alpha->id,
            'sku' => 'A-CATALOG-01',
            'sale_price' => '12.3400',
            'is_active' => true,
        ]);
        $alphaSecondVariant = ProductVariant::factory()->create([
            'product_id' => $alpha->id,
            'sku' => 'A-CATALOG-02',
            'sale_price' => '15.0000',
            'is_active' => true,
        ]);
        $this->configureSalesPricing($alphaFirstVariant, '5.0000', '7.5000');
        StockBalance::query()->create([
            'variant_id' => $alphaFirstVariant->id,
            'location_id' => $this->branch->id,
            'quantity_on_hand' => '7.0000',
            'quantity_reserved' => '2.0000',
            'quantity_available' => '5.0000',
        ]);

        $beta = Product::factory()->create([
            'name' => 'B Unknown Size',
            'category_id' => $categoryId,
            'status' => 'active',
            'is_active' => true,
            'has_fixed_selling_price' => false,
            'sale_price' => '99.0000',
        ]);
        ProductVariant::factory()->create([
            'product_id' => $beta->id,
            'sku' => 'B-CATALOG-01',
            'sale_price' => '18.5000',
            'is_active' => true,
        ]);
        ProductVariant::factory()->create([
            'product_id' => $beta->id,
            'sku' => 'B-CATALOG-02',
            'sale_price' => '19.5000',
            'is_active' => true,
        ]);
        $unallocatedVariant = ProductVariant::factory()->create([
            'product_id' => $beta->id,
            'sku' => 'B-CATALOG-UNALLOCATED',
            'is_active' => true,
        ]);
        DB::table('product_variants')
            ->where('id', $unallocatedVariant->id)
            ->update(['unallocated_product_id' => $alpha->id]);

        $largeCatalogRuns = $runThreeMeasurements($generateCurrentCatalog);
        $largeLegacyRuns = $runThreeMeasurements($generateLegacyCatalog);
        $smallCatalog = $smallCatalogRuns[0]['payload'];
        $largeCatalog = $largeCatalogRuns[0]['payload'];

        $this->assertSame($smallCatalog, $smallLegacyRuns[0]['payload']);
        $this->assertSame($largeCatalog, $largeLegacyRuns[0]['payload']);
        $this->assertSame($smallLegacyRuns[0]['payload'], $smallLegacyRuns[1]['payload']);
        $this->assertSame($smallLegacyRuns[0]['payload'], $smallLegacyRuns[2]['payload']);
        $this->assertSame($largeLegacyRuns[0]['payload'], $largeLegacyRuns[1]['payload']);
        $this->assertSame($largeLegacyRuns[0]['payload'], $largeLegacyRuns[2]['payload']);
        $this->assertSame($smallCatalog, $smallCatalogRuns[1]['payload']);
        $this->assertSame($smallCatalog, $smallCatalogRuns[2]['payload']);
        $this->assertSame($largeCatalog, $largeCatalogRuns[1]['payload']);
        $this->assertSame($largeCatalog, $largeCatalogRuns[2]['payload']);
        $this->assertCount(1, $smallCatalog['items']);
        $this->assertSame('100.0000', $smallCatalog['items'][0]['variants'][0]['price']);
        $this->assertSame('10.0000', $smallCatalog['items'][0]['variants'][0]['available']);
        $this->assertSame(['A Catalog', 'B Unknown Size', 'Z Catalog Existing'], array_column($largeCatalog['items'], 'name'));
        $this->assertSame(3, $largeCatalog['total']);
        $this->assertSame(1, $largeCatalog['page']);
        $this->assertSame(1, $largeCatalog['last_page']);

        $alphaPayload = $largeCatalog['items'][0];
        $this->assertSame([
            (int) $alphaFirstVariant->id,
            (int) $alphaSecondVariant->id,
        ], array_column($alphaPayload['variants'], 'id'));
        $this->assertSame(['A-CATALOG-01', 'A-CATALOG-02'], array_column($alphaPayload['variants'], 'sku'));
        $this->assertSame(['25.0000', '25.0000'], array_column($alphaPayload['variants'], 'price'));
        $this->assertSame(['5.0000', '0.0000'], array_column($alphaPayload['variants'], 'available'));
        $this->assertSame('5.0000', $alphaPayload['discounts'][0]['value']);
        $this->assertSame('7.5000', $alphaPayload['variants'][0]['taxes'][0]['rate']);

        $betaPayload = $largeCatalog['items'][1];
        $this->assertSame(['18.5000', '19.5000'], array_column($betaPayload['variants'], 'price'));
        $this->assertSame(['0.0000', '0.0000'], array_column($betaPayload['variants'], 'available'));
        $this->assertNotContains((int) $unallocatedVariant->id, array_column($betaPayload['variants'], 'id'));
        $this->assertNull($betaPayload['variants'][0]['size']);
        $this->assertStringStartsWith('B Unknown Size', $betaPayload['variants'][0]['label']);
        $this->assertSame(5, array_sum(array_map(
            static fn (array $product): int => count($product['variants']),
            $largeCatalog['items'],
        )));

        $summarize = static function (array $runs): array {
            $median = static function (string $metric) use ($runs): float {
                $values = array_column($runs, $metric);
                sort($values, SORT_NUMERIC);

                return (float) $values[intdiv(count($values), 2)];
            };

            return [
                'product_count' => $runs[0]['product_count'],
                'variant_count' => $runs[0]['variant_count'],
                'query_count' => $runs[0]['query_count'],
                'variant_lookup_queries' => $runs[0]['variant_lookup_queries'],
                'product_eager_queries' => $runs[0]['product_eager_queries'],
                'repeated_variant_queries' => $runs[0]['repeated_variant_queries'],
                'repeated_product_queries' => $runs[0]['repeated_product_queries'],
                'sql_time_ms_median' => $median('sql_time_ms'),
                'catalog_wall_time_ms_median' => $median('wall_time_ms'),
                'peak_memory_bytes_max' => max(array_column($runs, 'peak_memory_bytes')),
                'peak_memory_delta_bytes_max' => max(array_column($runs, 'peak_memory_delta_bytes')),
                'payload_sha256' => $runs[0]['payload_sha256'],
                'variant_fingerprints' => $runs[0]['variant_fingerprints'],
                'product_fingerprints' => $runs[0]['product_fingerprints'],
            ];
        };

        fwrite(STDERR, 'POS_CATALOG_MEASUREMENTS '.json_encode([
            'one_variant' => [
                'before' => $summarize($smallLegacyRuns),
                'after' => $summarize($smallCatalogRuns),
            ],
            'five_variants' => [
                'before' => $summarize($largeLegacyRuns),
                'after' => $summarize($largeCatalogRuns),
            ],
        ], JSON_THROW_ON_ERROR).PHP_EOL);

        $this->assertSame([1], array_values(array_unique(array_column($smallLegacyRuns, 'variant_lookup_queries'))));
        $this->assertSame([1], array_values(array_unique(array_column($smallLegacyRuns, 'product_eager_queries'))));
        $this->assertSame([5], array_values(array_unique(array_column($largeLegacyRuns, 'variant_lookup_queries'))));
        $this->assertSame([5], array_values(array_unique(array_column($largeLegacyRuns, 'product_eager_queries'))));
        $this->assertSame([1], array_values(array_unique(array_column($smallCatalogRuns, 'variant_lookup_queries'))));
        $this->assertSame([0], array_values(array_unique(array_column($smallCatalogRuns, 'product_eager_queries'))));
        $this->assertSame([1], array_values(array_unique(array_column($largeCatalogRuns, 'variant_lookup_queries'))));
        $this->assertSame([0], array_values(array_unique(array_column($largeCatalogRuns, 'product_eager_queries'))));
        $this->assertSame(22, $smallLegacyRuns[0]['query_count']);
        $this->assertSame(38, $largeLegacyRuns[0]['query_count']);
        $this->assertSame(21, $smallCatalogRuns[0]['query_count']);
        $this->assertSame(29, $largeCatalogRuns[0]['query_count']);
        $this->assertSame(16, $largeLegacyRuns[0]['query_count'] - $smallLegacyRuns[0]['query_count']);
        $this->assertSame(8, $largeCatalogRuns[0]['query_count'] - $smallCatalogRuns[0]['query_count']);
    }

    public function test_offline_catalog_throws_when_a_serialized_variant_is_missing(): void
    {
        $missingVariant = ProductVariant::factory()->create([
            'product_id' => $this->variant->product_id,
            'sku' => 'MISSING-CATALOG-VARIANT',
            'is_active' => true,
        ]);
        $missingVariantId = (int) $missingVariant->id;
        $variantDeleted = false;
        DB::listen(static function (QueryExecuted $query) use (&$variantDeleted, $missingVariantId): void {
            $sql = strtolower(preg_replace('/[`"\[\]]/', '', trim($query->sql)));
            if (! $variantDeleted && str_starts_with($sql, 'select') && str_contains($sql, ' from taxes ')) {
                $variantDeleted = true;
                DB::table('product_variants')->where('id', $missingVariantId)->delete();
            }
        });

        try {
            app(PosTerminalCatalog::class)->offlineCatalogPage($this->actor, (int) $this->branch->id, 1);
            $this->fail('A variant missing after catalog serialization was silently skipped.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(ProductVariant::class, $exception->getModel());
            $this->assertContains($missingVariantId, $exception->getIds());
        }

        $this->assertTrue($variantDeleted, 'The fixture must remove the variant between page serialization and model loading.');
    }

    public function test_offline_catalog_rejects_an_unassigned_branch(): void
    {
        $unassignedBranch = Location::create([
            'name' => 'Unassigned catalog branch',
            'type' => 'branch',
            'is_active' => true,
        ]);

        try {
            app(PosTerminalCatalog::class)->offlineCatalogPage($this->actor, (int) $unassignedBranch->id, 1);
            $this->fail('The POS catalog was returned for a branch outside the actor scope.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_offline_catalog_is_scoped_and_supplies_configured_payment_methods(): void
    {
        $terminal = Livewire::test(PosTerminal::class);
        $scope = $terminal->instance()->offlineScope;
        $page = $terminal->instance()->offlineCatalogPage(1);
        $this->assertSame($scope, $page['scope']);
        $this->assertSame((int) $this->variant->id, $page['catalog']['items'][0]['variants'][0]['id']);
        $this->assertSame('10.0000', $page['catalog']['items'][0]['variants'][0]['available']);
        $this->assertSame((int) $this->method->id, $page['payment_methods'][0]['id']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('pos_transactions', 0);
    }

    public function test_checkout_prices_discount_and_tax_with_one_accountless_non_cash_method(): void
    {
        $this->configureSalesPricing($this->variant, '10', '14');
        $card = PaymentMethod::factory()->create(['type' => 'card', 'requires_reference' => true, 'available_in_pos' => true]);
        $this->shift->update(['status' => 'closed', 'closed_at' => now()]);
        app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $card->id, null);
        $this->shift = app(PosShiftService::class)->open($this->actor, (int) $this->shift->pos_device_id,
            (int) $this->cash->id, '0', (string) Str::uuid7());
        $discountId = $this->variant->product->discounts()->firstOrFail()->id;
        $quote = app(PosTerminalCatalog::class)->quote($this->actor, (int) $this->branch->id,
            [$this->variant->id => ['quantity' => '1', 'discount_id' => $discountId]]);
        $this->assertSame('102.6000', $quote['total_amount']);
        $payload = $this->payload();
        $payload['items'][0]['discount_id'] = $discountId;
        $payload['tenders'] = [['payment_method_id' => $card->id, 'amount' => '102.60', 'external_reference' => 'CARD-123']];
        $payload['cash_received'] = '0';
        $transaction = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $payload);
        $this->assertSame('102.6000', $transaction->salesInvoice->total_amount);
        $this->assertSame('0.0000', $transaction->result_payload['cash_change']);
        $this->assertSame('0.0000', app(TreasuryService::class)->balance($this->actor, $this->cash));
        $payment = Payment::where('pos_transaction_id', $transaction->id)->firstOrFail();
        $this->assertNull($payment->treasury_account_id);
        $this->assertDatabaseMissing('treasury_operations', ['payment_id' => $payment->id]);
        $this->assertDatabaseCount('payments', 1);
    }

    #[TestWith(['cash', false])]
    #[TestWith(['card', false])]
    #[TestWith(['bank_transfer', false])]
    #[TestWith(['wallet', false])]
    #[TestWith(['other', false])]
    #[TestWith(['cash', true])]
    #[TestWith(['card', true])]
    #[TestWith(['bank_transfer', true])]
    #[TestWith(['wallet', true])]
    #[TestWith(['other', true])]
    public function test_every_payment_type_preserves_decimal_amounts_online_and_offline(string $type, bool $offline): void
    {
        $this->prepareDecimalPaymentSession();
        $method = $type === 'cash' ? $this->method : PaymentMethod::factory()->create([
            'type' => $type, 'requires_reference' => true, 'available_in_pos' => true,
        ]);
        if ($type !== 'cash') {
            app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $method->id, null);
        }

        foreach (['346.5' => '346.5000', '346.57' => '346.5700', '0.01' => '0.0100'] as $amount => $expected) {
            $this->variant->product()->update(['sale_price' => $amount]);
            $reference = $type === 'cash' ? '' : 'DECIMAL-'.strtoupper($type).'-'.$amount;
            $cashReceived = $type === 'cash' ? '400.00' : '0';

            if ($offline) {
                $envelope = $this->registeredOfflineSale();
                $envelope['sale']['tenders'] = [[
                    'payment_method_id' => $method->id, 'amount' => $amount, 'external_reference' => $reference,
                ]];
                $envelope['sale']['cash_received'] = $cashReceived;
                $sync = app(PosOfflineSaleSyncService::class);
                $result = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);
                $this->assertSame('completed', $result['status']);
                $transaction = PosTransaction::where('client_transaction_id', $envelope['client_transaction_id'])->sole();
                $beforeRetry = $this->snapshot();
                $retry = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);
                $this->assertSame($result['transaction_uuid'], $retry['transaction_uuid']);
                $this->assertSame($beforeRetry, $this->snapshot());
            } else {
                $terminal = Livewire::test(PosTerminal::class)
                    ->call('addProduct', (int) $this->variant->product_id)
                    ->call('openCheckout')
                    ->call('selectPaymentMethod', (int) $method->id)
                    ->set('tenders.'.$method->id.'.amount', $amount)
                    ->set('tenders.'.$method->id.'.external_reference', $reference)
                    ->set('cashReceived', $cashReceived);
                $clientTransactionId = $terminal->instance()->clientTransactionId;
                $this->assertTrue($terminal->instance()->checkoutTotals()['fully_allocated']);
                $terminal->call('checkout')->assertHasNoErrors();
                $transaction = PosTransaction::where('client_transaction_id', $clientTransactionId)->sole();
            }

            $this->assertSame($expected, $transaction->salesInvoice->total_amount);
            $this->assertSame($expected, $transaction->result_payload['payments'][0]['base_amount']);
            $this->assertSame($expected, $transaction->result_payload['payments'][0]['amount']);
            $payment = Payment::where('payment_method_id', $method->id)->latest('id')->firstOrFail();
            $this->assertSame($expected, $payment->amount);
            $this->assertSame($expected, $payment->base_amount);
            $this->assertDatabaseHas('payment_allocations', ['payment_id' => $payment->id, 'amount' => $expected]);
        }

        $this->assertDatabaseCount('payments', 3);
        $this->assertSame($type === 'cash' ? '693.0800' : '0.0000', app(TreasuryService::class)->balance($this->actor, $this->cash));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_decimal_split_payment_preserves_surcharges_and_cash_change(bool $offline): void
    {
        $this->prepareDecimalPaymentSession();
        $this->variant->product()->update(['sale_price' => '350']);
        $card = PaymentMethod::factory()->create([
            'type' => 'card', 'requires_reference' => true, 'available_in_pos' => true,
            'surcharge_enabled' => true, 'surcharge_type' => 'percentage', 'surcharge_value' => '4.0000',
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $card->id, null);

        if ($offline) {
            $envelope = $this->registeredOfflineSale();
            $envelope['sale']['manual_discount_type'] = 'percentage';
            $envelope['sale']['manual_discount_value'] = '1';
            $envelope['sale']['tenders'] = [
                ['payment_method_id' => $this->method->id, 'amount' => '100.25'],
                ['payment_method_id' => $card->id, 'amount' => '246.25', 'external_reference' => 'DECIMAL-SPLIT'],
            ];
            $envelope['sale']['cash_received'] = '120.50';
            $envelope['quote'] = app(PosTerminalCatalog::class)->quote($this->actor, (int) $this->branch->id,
                [$this->variant->id => ['quantity' => '1', 'discount_id' => null]], 'percentage', '1');
            $envelope['quote']['items'] = array_values(array_map(fn (array $item): array => array_intersect_key($item, array_flip([
                'variant_id', 'quantity', 'discount_id', 'unit_price', 'subtotal', 'discount_amount', 'tax_amount',
                'line_total', 'manual_discount_amount',
            ])), $envelope['quote']['items']));
            $result = app(PosOfflineSaleSyncService::class)->synchronize($this->actor, $this->shift->posDevice, $envelope);
            $this->assertSame('completed', $result['status']);
            $transaction = PosTransaction::where('client_transaction_id', $envelope['client_transaction_id'])->sole();
        } else {
            $terminal = Livewire::test(PosTerminal::class)
                ->call('addProduct', (int) $this->variant->product_id)
                ->call('openCheckout')
                ->set('manualDiscountType', 'percentage')
                ->set('manualDiscountValue', '1')
                ->set('tenders.'.$this->method->id.'.amount', '100.25')
                ->call('beginAddPaymentMethod')
                ->set('pendingPaymentMethodId', (int) $card->id)
                ->call('addPaymentMethod')
                ->assertSet('tenders.'.$card->id.'.amount', '246.25')
                ->set('tenders.'.$card->id.'.external_reference', 'DECIMAL-SPLIT')
                ->set('cashReceived', '120.50');
            $terminal->call('checkout')->assertHasNoErrors();
            $transaction = PosTransaction::sole();
        }

        $this->assertSame('346.5000', $transaction->salesInvoice->total_amount);
        $this->assertSame('20.2500', $transaction->result_payload['cash_change']);
        $this->assertSame('9.8500', $transaction->result_payload['surcharge_amount']);
        $this->assertSame('356.3500', $transaction->result_payload['payable_amount']);
        $this->assertSame('100.2500', app(TreasuryService::class)->balance($this->actor, $this->cash));
        $this->assertSame('256.1000', Payment::where('payment_method_id', $card->id)->sole()->amount);
        $this->assertDatabaseCount('payments', 2);
    }

    private function prepareDecimalPaymentSession(): void
    {
        $this->withSession([LocationContext::SESSION_KEY => $this->branch->id]);
        $this->app['request']->setLaravelSession($this->app['session.store']);
        $this->app->rebinding('request', function (Application $application, Request $request): void {
            $request->setLaravelSession($application['session.store']);
        });
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function test_cashier_tax_selection_is_preserved_in_online_and_offline_invoices(bool $applyTaxes, bool $offline): void
    {
        $this->configureSalesPricing($this->variant, '10', '14');
        $discountId = $this->variant->product->discounts()->firstOrFail()->id;
        $cart = [$this->variant->id => ['quantity' => '1', 'discount_id' => $discountId]];
        $quote = app(PosTerminalCatalog::class)->quote($this->actor, (int) $this->branch->id, $cart, 'fixed', '5', $applyTaxes);
        $expectedTotal = $applyTaxes ? '96.9000' : '85.0000';
        $expectedTax = $applyTaxes ? '11.9000' : '0.0000';
        $this->assertSame($expectedTotal, $quote['total_amount']);
        $this->assertSame($expectedTax, $quote['tax_amount']);
        $payload = $this->payload();
        $payload['items'][0]['discount_id'] = $discountId;
        $payload['manual_discount_type'] = 'fixed';
        $payload['manual_discount_value'] = '5';
        $payload['apply_taxes'] = $applyTaxes;
        $payload['tenders'][0]['amount'] = $expectedTotal;
        $payload['cash_received'] = '100.50';

        if ($offline) {
            $envelope = $this->registeredOfflineSale();
            $envelope['sale'] = $payload;
            $envelope['quote'] = $quote;
            $envelope['quote']['items'] = array_values(array_map(fn (array $item): array => array_intersect_key($item, array_flip([
                'variant_id', 'quantity', 'discount_id', 'unit_price', 'subtotal', 'discount_amount', 'tax_amount',
                'line_total', 'manual_discount_amount',
            ])), $quote['items']));
            $sync = app(PosOfflineSaleSyncService::class);
            $result = $sync->synchronize($this->actor, $this->shift->posDevice, $envelope);
            $this->assertSame('completed', $result['status']);
            $transaction = PosTransaction::where('client_transaction_id', $envelope['client_transaction_id'])->sole();
            $beforeRetry = $this->snapshot();
            $this->assertSame($result['transaction_uuid'], $sync->synchronize($this->actor, $this->shift->posDevice, $envelope)['transaction_uuid']);
            $this->assertSame($beforeRetry, $this->snapshot());
        } else {
            $transaction = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $payload, $quote);
        }

        $this->assertSame($applyTaxes, $transaction->result_payload['apply_taxes']);
        $this->assertSame($expectedTotal, $transaction->salesInvoice->total_amount);
        $this->assertSame($expectedTax, $transaction->salesInvoice->tax_amount);
        $this->assertSame($expectedTax, $transaction->salesOrder->tax_amount);
        $line = $transaction->salesOrder->items()->sole();
        $this->assertCount($applyTaxes ? 1 : 0, $line->commercial_snapshot['taxes']);
        $this->assertSame($expectedTax, $transaction->salesInvoice->items()->sole()->tax_amount);
        $this->assertSame($expectedTotal, Payment::sole()->amount);
        $this->assertSame($expectedTotal, app(TreasuryService::class)->balance($this->actor, $this->cash));
        $this->assertSame($applyTaxes ? '3.6000' : '15.5000', $transaction->result_payload['cash_change']);
        $this->assertSame(1, $this->variant->product->taxes()->count());

        $beforeConflict = $this->snapshot();
        $payload['apply_taxes'] = ! $applyTaxes;
        try {
            app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, $transaction->client_transaction_id, $payload);
            $this->fail('A replay changed the original tax selection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('client_transaction_id', $exception->errors());
        }
        $this->assertSame($beforeConflict, $this->snapshot());
    }

    public function test_tax_toggle_reprices_checkout_and_preserves_legacy_payloads(): void
    {
        $this->prepareDecimalPaymentSession();
        $this->configureSalesPricing($this->variant, '0', '14');
        $checkout = app(PosCheckoutService::class);
        $legacy = $this->payload();
        $this->assertSame($checkout->payloadFingerprint($legacy), $checkout->payloadFingerprint($legacy + ['apply_taxes' => true]));
        $this->assertNotSame($checkout->payloadFingerprint($legacy), $checkout->payloadFingerprint($legacy + ['apply_taxes' => false]));
        foreach ([null, 'false', []] as $invalid) {
            try {
                $checkout->payloadFingerprint($legacy + ['apply_taxes' => $invalid]);
                $this->fail('An invalid tax selection was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('apply_taxes', $exception->errors());
            }
        }

        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout')
            ->assertSet('tenders.'.$this->method->id.'.amount', '114')
            ->set('applyTaxes', false)
            ->assertSet('tenders.'.$this->method->id.'.amount', '100')
            ->assertSet('cashReceived', '100')
            ->set('cashReceived', '120.50')
            ->set('applyTaxes', true)
            ->assertSet('tenders.'.$this->method->id.'.amount', '114')
            ->assertSet('cashReceived', '120.5')
            ->set('applyTaxes', false);
        $this->assertSame('0.0000', $terminal->instance()->cartQuote['tax_amount']);
        $this->assertSame('20.5000', $terminal->instance()->checkoutTotals()['cash_change']);
        $restored = Livewire::test(PosTerminal::class)->assertSet('applyTaxes', false);
        $this->assertSame('0.0000', $restored->instance()->cartQuote['tax_amount']);
        $terminal->call('checkout')->assertHasNoErrors()->assertSet('applyTaxes', true);
        $this->assertSame('0.0000', PosTransaction::sole()->salesInvoice->tax_amount);
    }

    public function test_checkout_rejects_a_non_cash_method_disabled_after_the_screen_loaded(): void
    {
        $wallet = PaymentMethod::factory()->create([
            'name' => 'Vodafone Cash',
            'type' => 'wallet',
            'requires_reference' => true,
            'available_in_pos' => true,
        ]);
        $management = app(PosDeviceManagement::class);
        $management->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $wallet->id, null);
        $payload = $this->payload();
        $payload['tenders'] = [[
            'payment_method_id' => $wallet->id,
            'amount' => '100',
            'external_reference' => 'WALLET-REF-001',
        ]];
        $payload['cash_received'] = '0';
        $management->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $wallet->id, null, false);
        $before = $this->snapshot();

        try {
            app(PosCheckoutService::class)->checkout(
                $this->actor,
                (int) $this->shift->id,
                (string) Str::uuid7(),
                $payload,
            );
            $this->fail('Checkout accepted a payment method disabled after the screen loaded.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                [__('pos.validation.payment_method_unavailable')],
                $exception->errors()['tenders'],
            );
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_manual_discount_and_split_payment_surcharge_are_snapshotted_and_reconciled(): void
    {
        $card = PaymentMethod::factory()->create([
            'type' => 'card',
            'requires_reference' => true,
            'available_in_pos' => true,
            'surcharge_enabled' => true,
            'surcharge_type' => 'percentage',
            'surcharge_value' => '1.0000',
        ]);
        $this->shift->update(['status' => 'closed', 'closed_at' => now()]);
        app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $card->id, null);
        $this->shift = app(PosShiftService::class)->open($this->actor, (int) $this->shift->pos_device_id,
            (int) $this->cash->id, '0', (string) Str::uuid7());
        $splitTerminal = Livewire::test(PosTerminal::class)
            ->set('cartQuote.total_amount', '2500.0000')
            ->set('tenders', [
                $this->method->id => ['amount' => '1500', 'external_reference' => ''],
                $card->id => ['amount' => '1000', 'external_reference' => 'CARD-123'],
            ]);
        $this->assertSame('10.0000', $splitTerminal->instance()->checkoutTotals()['surcharge']);
        $this->assertSame('10.0000', $splitTerminal->instance()->checkoutTotals()['method_surcharges'][$card->id]);

        $payload = $this->payload();
        $payload['manual_discount_type'] = 'fixed';
        $payload['manual_discount_value'] = '20';
        $payload['tenders'] = [
            ['payment_method_id' => $this->method->id, 'amount' => '40'],
            ['payment_method_id' => $card->id, 'amount' => '40', 'external_reference' => 'CARD-123'],
            ['payment_method_id' => $card->id, 'amount' => '0.0000', 'external_reference' => ''],
        ];
        $payload['cash_received'] = '40';
        $invalidPayload = $payload;
        $invalidPayload['tenders'][2]['amount'] = '-0.01';
        $beforeInvalidCheckout = $this->snapshot();

        try {
            app(PosCheckoutService::class)->checkout(
                $this->actor,
                (int) $this->shift->id,
                (string) Str::uuid7(),
                $invalidPayload,
            );
            $this->fail('Checkout accepted a negative tender amount.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('tenders.2.amount', $exception->errors());
        }

        $this->assertSame($beforeInvalidCheckout, $this->snapshot());
        $transaction = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $payload);

        $this->assertSame('80.0000', $transaction->salesInvoice->total_amount);
        $this->assertSame('20.0000', $transaction->result_payload['manual_discount_amount']);
        $this->assertSame(
            '20.0000',
            $transaction->salesInvoice->items()->sole()->commercial_snapshot['order_pricing']['order_discount_amount'],
        );
        $this->assertSame('0.4000', $transaction->result_payload['surcharge_amount']);
        $this->assertSame('80.4000', $transaction->result_payload['payable_amount']);
        $this->assertSame('20.0000', $transaction->salesOrder->items()->sole()->commercial_snapshot['order_discount_amount']);
        $this->assertSame('40.0000', app(TreasuryService::class)->balance($this->actor, $this->cash));
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseHas('payments', [
            'payment_method_id' => $card->id,
            'base_amount' => '40.0000',
            'surcharge_amount' => '0.4000',
            'amount' => '40.4000',
        ]);
        $this->assertSame('80.0000', (string) DB::table('payment_allocations')->sum('amount'));
    }

    public function test_fixed_payment_surcharge_is_shown_calculated_once_and_refreshed_for_pos(): void
    {
        $this->variant->product()->update(['sale_price' => '2500']);
        $wallet = PaymentMethod::factory()->create([
            'type' => 'wallet',
            'requires_reference' => true,
            'available_in_pos' => true,
            'surcharge_enabled' => true,
            'surcharge_type' => 'fixed',
            'surcharge_value' => '50.0000',
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $this->actor,
            $this->shift->posDevice,
            (int) $wallet->id,
            null,
        );

        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout');
        $this->assertSame([
            $this->method->id => ['amount' => '2500.0000', 'external_reference' => ''],
        ], $terminal->instance()->tenders);
        $this->assertSame('2500.0000', $terminal->instance()->cashReceived);
        $options = collect($terminal->instance()->checkoutMethods());
        $walletOption = $options->firstWhere('id', (int) $wallet->id);
        $this->assertSame(true, $walletOption['surcharge_enabled']);
        $this->assertSame('fixed', $walletOption['surcharge_type']);
        $this->assertSame('50.0000', $walletOption['surcharge_value']);

        $terminal->call('selectPaymentMethod', (int) $wallet->id);
        $this->assertSame([
            $wallet->id => ['amount' => '2500.0000', 'external_reference' => ''],
        ], $terminal->instance()->tenders);
        $this->assertSame('0.00', $terminal->instance()->cashReceived);
        $this->assertSame('50.0000', $terminal->instance()->checkoutTotals()['surcharge']);
        $terminal->set('tenders.'.$wallet->id.'.amount', '-1');
        $this->assertFalse($terminal->instance()->checkoutTotals()['fully_allocated']);
        $terminal->set('tenders.'.$wallet->id.'.amount', '2500.0000');
        $terminal->assertSee(__('pos.payment.surcharge_rule', [
            'type' => __('pos.discount_types.fixed'),
            'value' => '50',
        ]));

        $terminal->set('tenders.'.$wallet->id.'.external_reference', 'WALLET-FIXED-50');
        $totals = $terminal->instance()->checkoutTotals();
        $this->assertSame('50.0000', $totals['surcharge']);
        $this->assertSame('50.0000', $totals['method_surcharges'][$wallet->id]);
        $this->assertSame('2550.0000', $totals['payable']);
        $terminal->assertSee('50.00')->assertSee('2550.00');

        $terminal->call('checkout')->assertHasNoErrors();
        $transaction = PosTransaction::query()->where('pos_session_id', $this->shift->id)->sole();
        $this->assertSame('2500.0000', $transaction->salesInvoice->total_amount);
        $this->assertSame('50.0000', $transaction->result_payload['surcharge_amount']);
        $this->assertSame('2550.0000', $transaction->result_payload['payable_amount']);
        $payment = Payment::query()->where('pos_transaction_id', $transaction->id)->sole();
        $this->assertSame('fixed', $payment->surcharge_type);
        $this->assertSame('50.0000', $payment->surcharge_value);
        $this->assertSame('50.0000', $payment->surcharge_amount);
        $this->assertSame('2500.0000', $payment->base_amount);
        $this->assertSame('2550.0000', $payment->amount);
        $this->assertSame('2500.0000', (string) DB::table('payment_allocations')->sum('amount'));

        $wallet->update(['surcharge_value' => '75.0000']);
        $refreshedMethods = collect($terminal->instance()->offlineCatalogPage(1)['payment_methods']);
        $this->assertSame('75.0000', $refreshedMethods->firstWhere('id', (int) $wallet->id)['surcharge_value']);
    }

    public function test_add_payment_method_allocates_only_the_remaining_amount_and_calculates_cash_change(): void
    {
        $this->variant->product()->update(['sale_price' => '100']);
        $card = PaymentMethod::factory()->create([
            'type' => 'card',
            'requires_reference' => true,
            'available_in_pos' => true,
            'surcharge_enabled' => true,
            'surcharge_type' => 'percentage',
            'surcharge_value' => '1.0000',
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod(
            $this->actor,
            $this->shift->posDevice,
            (int) $card->id,
            null,
        );

        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout')
            ->set('tenders.'.$this->method->id.'.amount', '40')
            ->call('beginAddPaymentMethod')
            ->set('pendingPaymentMethodId', (int) $card->id)
            ->call('addPaymentMethod');

        $this->assertSame('40.0000', $terminal->instance()->tenders[$this->method->id]['amount']);
        $this->assertSame('60.0000', $terminal->instance()->tenders[$card->id]['amount']);
        $this->assertSame('100.0000', $terminal->instance()->checkoutTotals()['allocated']);
        $this->assertSame('0.0000', $terminal->instance()->checkoutTotals()['remaining']);
        $this->assertSame('0.6000', $terminal->instance()->checkoutTotals()['surcharge']);

        $terminal->set('tenders.'.$card->id.'.external_reference', 'CARD-SPLIT-001')
            ->set('cashReceived', '50');
        $this->assertSame('10.0000', $terminal->instance()->checkoutTotals()['cash_change']);
        $terminal->call('checkout')->assertHasNoErrors();

        $transaction = PosTransaction::query()->where('pos_session_id', $this->shift->id)->sole();
        $this->assertSame('10.0000', $transaction->result_payload['cash_change']);
        $this->assertSame('100.0000', (string) DB::table('payment_allocations')->sum('amount'));
        $this->assertSame('0.6000', $transaction->result_payload['surcharge_amount']);
    }

    #[TestWith(['fixed', '50', '350.0000'])]
    #[TestWith(['percentage', '10', '360.0000'])]
    public function test_checkout_discount_updates_single_payment_allocation_without_reopening(string $type, string $value, string $expected): void
    {
        $this->variant->product()->update(['sale_price' => '400']);
        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout')
            ->set('manualDiscountType', $type)
            ->set('manualDiscountValue', $value)
            ->assertSet('showCheckout', true)
            ->assertSet('tenders.'.$this->method->id.'.amount', rtrim(rtrim($expected, '0'), '.'))
            ->assertSet('cashReceived', rtrim(rtrim($expected, '0'), '.'));
        $this->assertSame('0.0000', $terminal->instance()->checkoutTotals()['remaining']);
        $this->assertTrue($terminal->instance()->checkoutTotals()['fully_allocated']);

        $terminal->set('manualDiscountValue', '25');
        $repeatedTotal = $type === 'fixed' ? '375' : '300';
        $terminal->assertSet('tenders.'.$this->method->id.'.amount', $repeatedTotal);
        $terminal->set('manualDiscountType', null)
            ->assertSet('tenders.'.$this->method->id.'.amount', '400')
            ->assertSet('cashReceived', '400');
    }

    public function test_checkout_discount_preserves_manually_received_cash_and_recalculates_change(): void
    {
        $this->variant->product()->update(['sale_price' => '400']);
        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout')
            ->set('cashReceived', '400')
            ->set('manualDiscountType', 'fixed')
            ->set('manualDiscountValue', '50')
            ->assertSet('cashReceivedEdited', true)
            ->assertSet('tenders.'.$this->method->id.'.amount', '350');
        $this->assertSame('400', $terminal->instance()->cashReceived);
        $this->assertSame('50.0000', $terminal->instance()->checkoutTotals()['cash_change']);
    }

    public function test_checkout_discount_updates_single_card_surcharge_but_preserves_split_allocations(): void
    {
        $this->variant->product()->update(['sale_price' => '400']);
        $card = PaymentMethod::factory()->create([
            'type' => 'card', 'requires_reference' => false, 'available_in_pos' => true,
            'surcharge_enabled' => true, 'surcharge_type' => 'percentage', 'surcharge_value' => '2.0000',
        ]);
        app(PosDeviceManagement::class)->configurePaymentMethod($this->actor, $this->shift->posDevice, (int) $card->id, null);
        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout')
            ->call('selectPaymentMethod', (int) $card->id)
            ->set('manualDiscountType', 'fixed')
            ->set('manualDiscountValue', '50')
            ->assertSet('tenders.'.$card->id.'.amount', '350');
        $this->assertSame('7.0000', $terminal->instance()->checkoutTotals()['surcharge']);
        $this->assertSame('357.0000', $terminal->instance()->checkoutTotals()['payable']);

        $terminal->set('manualDiscountType', null)
            ->call('selectPaymentMethod', (int) $this->method->id)
            ->set('tenders.'.$this->method->id.'.amount', '100')
            ->call('beginAddPaymentMethod')
            ->set('pendingPaymentMethodId', (int) $card->id)
            ->call('addPaymentMethod')
            ->set('manualDiscountType', 'fixed');
        $this->assertSame('100', $terminal->instance()->tenders[$this->method->id]['amount']);
        $this->assertSame('300', $terminal->instance()->tenders[$card->id]['amount']);
        $this->assertSame('-50.0000', $terminal->instance()->checkoutTotals()['remaining']);
        $this->assertFalse($terminal->instance()->checkoutTotals()['fully_allocated']);
        $terminal->set('tenders.'.$card->id.'.amount', '250');
        $this->assertTrue($terminal->instance()->checkoutTotals()['fully_allocated']);
        $this->assertSame('5.0000', $terminal->instance()->checkoutTotals()['surcharge']);
    }

    public function test_fixed_manual_discount_cash_checkout_posts_and_replays_with_the_same_operation_key(): void
    {
        $this->variant->product()->update(['sale_price' => '2500']);
        $payload = $this->payload();
        $payload['manual_discount_type'] = 'fixed';
        $payload['manual_discount_value'] = '500';
        $payload['tenders'][0]['amount'] = '2000';
        $payload['cash_received'] = '2000';
        $key = (string) Str::uuid7();
        $checkout = app(PosCheckoutService::class);
        $transaction = $checkout->checkout($this->actor, (int) $this->shift->id, $key, $payload);

        $this->assertSame('2000.0000', $transaction->salesInvoice->total_amount);
        $this->assertSame('500.0000', $transaction->result_payload['manual_discount_amount']);
        $this->assertSame($transaction->payload_hash, $checkout->payloadFingerprint($payload));
        $payment = Payment::query()->where('pos_transaction_id', $transaction->id)->sole();
        $this->assertSame('2000.0000', $payment->base_amount);
        $this->assertSame('2000.0000', $payment->amount);

        $replay = $checkout->checkout($this->actor, (int) $this->shift->id, $key, $payload);
        $this->assertSame($transaction->id, $replay->id);

        $changedPayload = $payload;
        $changedPayload['manual_discount_value'] = '400';
        $changedPayload['tenders'][0]['amount'] = '2100';
        $changedPayload['cash_received'] = '2100';
        try {
            $checkout->checkout($this->actor, (int) $this->shift->id, $key, $changedPayload);
            $this->fail('A changed checkout payload reused a completed operation key.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('client_transaction_id', $exception->errors());
        }

        $this->assertDatabaseCount('pos_transactions', 1);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    #[TestWith(['fixed', '101'])]
    #[TestWith(['percentage', '101'])]
    #[TestWith(['fixed', '-1'])]
    public function test_manual_discount_rejects_negative_or_excess_values_without_writes(string $type, string $value): void
    {
        $payload = $this->payload();
        $payload['manual_discount_type'] = $type;
        $payload['manual_discount_value'] = $value;
        $before = $this->snapshot();

        try {
            app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $payload);
            $this->fail('An invalid manual discount was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('manual_discount_value', $exception->errors());
        }

        $this->assertSame($before, $this->snapshot());
    }

    #[TestWith(['underpaid'])]
    #[TestWith(['short_cash'])]
    #[TestWith(['closed_shift'])]
    #[TestWith(['insufficient_stock'])]
    public function test_invalid_checkout_preserves_all_documents_stock_and_finances(string $case): void
    {
        $payload = $this->payload();
        if ($case === 'underpaid') {
            $payload['tenders'][0]['amount'] = '99';
        } elseif ($case === 'short_cash') {
            $payload['cash_received'] = '99';
        } elseif ($case === 'closed_shift') {
            app(PosShiftService::class)->close($this->actor, (int) $this->shift->id,
                ['counted_cash' => '0', 'tender_counts' => []], (string) Str::uuid7());
        } else {
            $payload['items'][0]['quantity'] = '11';
        }
        $before = $this->snapshot();
        try {
            app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, (string) Str::uuid7(), $payload);
            $this->fail('Invalid checkout accepted.');
        } catch (ValidationException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_late_checkout_failure_rolls_back_and_same_key_can_retry(): void
    {
        $before = $this->snapshot();
        $shouldFail = true;
        Event::listen('eloquent.updated: '.PosTransaction::class, function (PosTransaction $transaction) use (&$shouldFail): void {
            if ($shouldFail && $transaction->sync_status === 'completed') {
                throw new \RuntimeException('Late checkout failure');
            }
        });
        $key = (string) Str::uuid7();
        try {
            app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id, $key, $this->payload());
            $this->fail('Expected late failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Late checkout failure', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
        $shouldFail = false;
        $this->assertSame('completed', app(PosCheckoutService::class)
            ->checkout($this->actor, (int) $this->shift->id, $key, $this->payload())->sync_status);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_opening_payment_refreshes_prices_changed_after_adding_to_cart(): void
    {
        $terminal = Livewire::test(PosTerminal::class)->call('addProduct', (int) $this->variant->product_id);
        $this->variant->product->update(['sale_price' => '120']);
        $terminal->call('openCheckout')->assertHasNoErrors()
            ->assertSet('cartQuote.total_amount', '120.0000')
            ->assertSet('tenders.'.$this->method->id.'.amount', '120.0000')
            ->assertSet('cashReceived', '120.0000');
    }

    #[TestWith(['price', '120.0000'])]
    #[TestWith(['tax', '114.0000'])]
    public function test_changed_prices_or_taxes_require_review_and_checkout_can_retry(string $change, string $total): void
    {
        $terminal = Livewire::test(PosTerminal::class)->call('addProduct', (int) $this->variant->product_id)->call('openCheckout');
        $key = $terminal->get('clientTransactionId');
        if ($change === 'price') {
            $this->variant->product->update(['sale_price' => '120']);
        } else {
            $this->configureSalesPricing($this->variant, '0', '14');
        }
        $terminal->call('checkout')->assertHasErrors(['cart'])
            ->assertSet('cartQuote.total_amount', $total)->assertSet('showCheckout', false)->assertSet('tenders', []);
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertSame($key, $terminal->get('clientTransactionId'));
        $terminal->call('openCheckout')->assertSet('tenders.'.$this->method->id.'.amount', $total)
            ->call('checkout')->assertHasNoErrors();
        $transaction = PosTransaction::firstOrFail();
        $this->assertNotSame($key, $transaction->client_transaction_id);
        $this->assertSame($total, $transaction->salesInvoice->total_amount);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_terminal_retries_committed_checkout_after_response_loss_even_when_stock_is_depleted(): void
    {
        $terminal = Livewire::test(PosTerminal::class)->set('cart', [
            $this->variant->id => ['quantity' => '10', 'discount_id' => null],
        ])->call('openCheckout');
        $payload = $this->payload();
        $payload['items'][0]['quantity'] = '10';
        $payload['tenders'][0]['amount'] = '1000';
        $payload['cash_received'] = '1000';
        $transaction = app(PosCheckoutService::class)->checkout($this->actor, (int) $this->shift->id,
            $terminal->get('clientTransactionId'), $payload);
        $this->assertDatabaseHas('stock_balances', ['variant_id' => $this->variant->id,
            'location_id' => $this->branch->id, 'quantity_available' => '0']);
        $terminal->call('checkout')->assertHasNoErrors()->assertSet('receiptUuid', $transaction->uuid);
        $this->assertDatabaseCount('pos_transactions', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_terminal_reconciles_a_committed_sale_after_the_checkout_payload_changes(): void
    {
        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout');
        $key = $terminal->get('clientTransactionId');
        $transaction = app(PosCheckoutService::class)->checkout(
            $this->actor,
            (int) $this->shift->id,
            $key,
            $this->payload(),
        );

        $terminal->set('cart', [
            $this->variant->id => ['quantity' => '2', 'discount_id' => null],
        ])->call('checkout')
            ->assertHasNoErrors()
            ->assertSet('receiptUuid', $transaction->uuid)
            ->assertSet('cart', []);

        $this->assertDatabaseCount('pos_transactions', 1);
        $this->assertDatabaseCount('sales_invoices', 1);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_customer_search_remains_available_when_empty_and_can_recover_and_settle_customer_invoice(): void
    {
        $customer = app(CustomerAccounts::class)->save($this->actor, ['location_id' => $this->branch->id, 'name' => 'Known customer']);
        $terminal = Livewire::test(PosTerminal::class)->call('addProduct', (int) $this->variant->product_id)->call('openCheckout');
        $terminal->set('customerSearch', 'NO_MATCH_123');
        $html = implode('', $terminal->effects['islandFragments']);
        $this->assertStringContainsString('wire:model.live.debounce.300ms="customerSearch"', $html);
        $this->assertStringContainsString('wire:model.live="customerId"', $html);
        $this->assertStringNotContainsString('Known customer', $html);
        $terminal->set('customerSearch', 'Known');
        $this->assertStringContainsString('Known customer', implode('', $terminal->effects['islandFragments']));
        $terminal->set('customerId', (int) $customer->id)->call('checkout')->assertHasNoErrors();
        $transaction = PosTransaction::firstOrFail();
        $this->assertDatabaseHas('customer_invoice_accounts', ['customer_id' => $customer->id, 'sales_invoice_id' => $transaction->sales_invoice_id]);
        $this->assertDatabaseHas('payments', ['pos_transaction_id' => $transaction->id, 'customer_id' => $customer->id]);
    }

    public function test_customer_controls_are_hidden_without_allocation_permission_and_checkout_cannot_bypass_it(): void
    {
        $this->actor->revokePermissionTo(PaymentsPermissions::ALLOCATE);
        Livewire::test(PosTerminal::class)->call('addProduct', (int) $this->variant->product_id)->call('openCheckout')
            ->assertDontSeeHtml('wire:model.live.debounce.300ms="customerSearch"')
            ->call('checkout')->assertForbidden();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('pos_transactions', 0);
    }

    /** @return array{TestResponse, list<array<string, mixed>>} */
    private function measureTerminalRequest(string $operation, Closure $request): array
    {
        app('livewire')->flushState();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = hrtime(true);
        try {
            $response = $request()->assertOk();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $patterns = [];
        foreach ($queries as $query) {
            $patterns[$query['query']] = ($patterns[$query['query']] ?? 0) + 1;
        }
        arsort($patterns);
        $metrics = ['phase' => getenv('POS_QUERY_PHASE') ?: 'current', 'operation' => $operation,
            'queries' => count($queries), 'database_ms' => round(array_sum(array_column($queries, 'time')), 2),
            'request_ms' => round((hrtime(true) - $start) / 1_000_000, 2)];
        $budgets = ['open' => 35, 'selectVariant' => 35, 'addProduct' => 32, 'changeQuantity' => 30, 'openCheckout' => 36,
            'setDiscount' => 30, 'removeFromCart' => 24, 'clearCart' => 24, 'addTender' => 35, 'removeTender' => 35,
            'paymentUpdate' => 35, 'closeCheckout' => 20, 'filter' => 35, 'page' => 35,
            'openReceipt' => 40, 'startNewSale' => 15, 'checkout' => 1000, 'printReceipt' => 40];
        fwrite(STDOUT, 'POS_QUERY '.json_encode($metrics, JSON_THROW_ON_ERROR).PHP_EOL);
        if ($output = getenv('POS_QUERY_OUTPUT')) {
            $this->assertSame(realpath(storage_path('framework')), realpath(dirname($output)));
            file_put_contents($output, json_encode($metrics + ['patterns' => $patterns], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        }
        $this->assertLessThanOrEqual($budgets[$operation], count($queries), 'POS request query costs must remain bounded.');
        $this->assertLessThanOrEqual(1, count(array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'information_schema.tables') && str_contains($query['query'], 'modules_permissions'))));
        if ($operation !== 'checkout') {
            $this->assertSame([], array_values(array_filter($queries,
                fn (array $query): bool => preg_match('/^\s*(insert|update|delete|replace)\b/i', $query['query']) === 1)),
                'Terminal display interactions must not write business data.');
        }

        return [$response, $queries];
    }

    private function terminalSnapshot(TestResponse $response): string
    {
        if (str_contains((string) $response->headers->get('Content-Type'), 'application/json')) {
            return $response->json('components.0.snapshot');
        }
        preg_match_all('/wire:snapshot="([^"]+)"/', $response->getContent(), $matches);
        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5);
            if (json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR)['memo']['name'] === PosTerminal::class) {
                return $snapshot;
            }
        }
        $this->fail('The terminal must return its Livewire snapshot.');
    }

    /** @param array<array-key, mixed> $parameters */
    private function terminalCall(TestResponse $response, string $method, array $parameters = [], ?string $island = null): TestResponse
    {
        $updates = [];
        if ($method === '$set') {
            $updates[$parameters[0]] = $parameters[1];
            $method = '$refresh';
            $parameters = [];
        }

        return $this->postJson(app('livewire')->getUpdateUri(), ['components' => [[
            'snapshot' => $this->terminalSnapshot($response), 'updates' => $updates,
            'calls' => [['path' => '', 'method' => $method, 'params' => $parameters,
                'metadata' => $island === null ? [] : ['island' => ['name' => $island, 'mode' => 'morph']],
            ]],
        ]]], ['X-Livewire' => 'true'])->assertOk();
    }

    public function test_terminal_buttons_and_payment_inputs_only_refresh_their_affected_regions(): void
    {
        $brand = Brand::factory()->create(['is_active' => true]);
        $size = Size::factory()->create(['is_active' => true]);
        $color = Color::factory()->create(['is_active' => true]);
        $this->variant->product->update(['brand_id' => $brand->id]);
        $this->variant->update(['size_id' => $size->id, 'color_id' => $color->id]);
        $this->configureSalesPricing($this->variant, '5', '14');
        $discountId = (string) $this->variant->product->discounts()->value('discounts.id');
        $customer = app(CustomerAccounts::class)->save($this->actor, ['location_id' => $this->branch->id, 'name' => 'POS control customer']);
        for ($index = 0; $index < 9; $index++) {
            $product = Product::factory()->create(['name' => 'POS control product '.$index, 'status' => 'active', 'is_active' => true]);
            $variant = ProductVariant::factory()->create(['product_id' => $product->id]);
            StockBalance::create(['variant_id' => $variant->id, 'location_id' => $this->branch->id,
                'quantity_on_hand' => '5', 'quantity_reserved' => '0', 'quantity_available' => '5']);
        }
        $response = $this->get('/admin/pos-terminal')->assertOk();
        $productId = (int) $this->variant->product_id;
        $variantId = (int) $this->variant->id;
        foreach ([
            ['filter', '$set', ['categoryId', (int) $this->variant->product->category_id], 'catalog', 'catalog'],
            ['filter', '$set', ['categoryId', null], 'catalog', 'catalog'],
            ['filter', '$set', ['brandId', (int) $brand->id], 'catalog', 'catalog'],
            ['filter', '$set', ['brandId', null], 'catalog', 'catalog'],
            ['filter', '$set', ['sizeId', (int) $size->id], 'catalog', 'catalog'],
            ['filter', '$set', ['sizeId', null], 'catalog', 'catalog'],
            ['filter', '$set', ['colorId', (int) $color->id], 'catalog', 'catalog'],
            ['filter', '$set', ['colorId', null], 'catalog', 'catalog'],
            ['filter', '$set', ['search', 'NO_POS_PRODUCT_MATCH'], 'catalog', 'catalog'],
            ['filter', '$set', ['search', ''], 'catalog', 'catalog'],
            ['page', 'nextPage', [], 'catalog', 'catalog'],
            ['page', 'previousPage', [], 'catalog', 'catalog'],
            ['addProduct', 'addProduct', [$productId], null, 'cart'],
            ['changeQuantity', 'changeQuantity', [$variantId, 1], 'cart', 'cart'],
            ['changeQuantity', 'changeQuantity', [$variantId, -1], 'cart', 'cart'],
            ['setDiscount', 'setDiscount', [$variantId, ''], 'cart', 'cart'],
            ['setDiscount', 'setDiscount', [$variantId, $discountId], 'cart', 'cart'],
            ['removeFromCart', 'removeFromCart', [$variantId], 'cart', 'cart'],
            ['addProduct', 'addProduct', [$productId], null, 'cart'],
            ['clearCart', 'clearCart', [], 'cart', 'cart'],
            ['addProduct', 'addProduct', [$productId], null, 'cart'],
            ['openCheckout', 'openCheckout', [], null, 'payment'],
            ['removeTender', 'removeTender', [(int) $this->method->id], 'payment', 'payment'],
            ['addTender', 'addTender', [(int) $this->method->id], 'payment', 'payment'],
            ['paymentUpdate', '$set', ['customerSearch', 'POS control'], 'payment', 'payment'],
            ['paymentUpdate', '$set', ['customerName', 'Walk in name'], 'payment', 'payment'],
            ['paymentUpdate', '$set', ['customerPhone', '01012345678'], 'payment', 'payment'],
            ['paymentUpdate', '$set', ['customerId', (int) $customer->id], 'payment', 'payment'],
            ['paymentUpdate', '$set', ['cashReceived', '120'], 'payment', 'payment'],
            ['paymentUpdate', '$set', ['tenders.'.$this->method->id.'.amount', '108.30'], 'payment', 'payment'],
            ['closeCheckout', '$set', ['showCheckout', false], 'payment', 'payment'],
        ] as [$operation, $method, $parameters, $island, $expectedRegion]) {
            [$response] = $this->measureTerminalRequest($operation,
                fn (): TestResponse => $this->terminalCall($response, $method, $parameters, $island));
            $this->assertNull($response->json('components.0.effects.html'));
            $fragments = implode('', $response->json('components.0.effects.islandFragments'));
            if ($method === '$set' && ! str_contains($parameters[0], '.')) {
                $state = json_decode($this->terminalSnapshot($response), true, flags: JSON_THROW_ON_ERROR)['data'];
                $this->assertSame($parameters[1], $state[$parameters[0]]);
            }
            $this->assertStringContainsString('|name='.$expectedRegion.'|', $fragments);
            $this->assertStringNotContainsString('fox-pos-recent', $fragments);
            if ($expectedRegion !== 'catalog') {
                $this->assertStringNotContainsString('fox-pos-catalog-toolbar', $fragments);
            }
        }
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_authenticated_terminal_requests_have_bounded_query_costs(): void
    {
        [$response] = $this->measureTerminalRequest('open', fn (): TestResponse => $this->get('/admin/pos-terminal'));
        foreach ([
            ['selectVariant', [(int) $this->variant->product_id, (int) $this->variant->id]],
            ['addProduct', [(int) $this->variant->product_id]],
            ['changeQuantity', [(int) $this->variant->id, 1]],
            ['openCheckout', []],
            ['checkout', []],
            ['printReceipt', []],
        ] as [$method, $parameters]) {
            $snapshot = $this->terminalSnapshot($response);
            [$response] = $this->measureTerminalRequest($method, fn (): TestResponse => $this->postJson(app('livewire')->getUpdateUri(), [
                'components' => [[
                    'snapshot' => $snapshot,
                    'updates' => $method === 'checkout' ? ['cashReceived' => '220'] : [],
                    'calls' => [['path' => '', 'method' => $method, 'params' => $parameters,
                        'metadata' => match ($method) {
                            'selectVariant' => ['island' => ['name' => 'catalog', 'mode' => 'morph']],
                            'changeQuantity' => ['island' => ['name' => 'cart', 'mode' => 'morph']],
                            default => [],
                        },
                    ]],
                ]],
            ], ['X-Livewire' => 'true']));
            if (in_array($method, ['selectVariant', 'addProduct', 'changeQuantity'], true)) {
                $this->assertNull($response->json('components.0.effects.html'));
                $fragments = implode('', $response->json('components.0.effects.islandFragments'));
                if ($method === 'selectVariant') {
                    $this->assertStringContainsString('fox-pos-product-card', $fragments);
                    $this->assertStringNotContainsString('fox-pos-cart-items', $fragments);
                } else {
                    $this->assertStringContainsString('fox-pos-cart-items', $fragments);
                    $this->assertStringNotContainsString('fox-pos-product-card', $fragments);
                    $this->assertStringNotContainsString('fox-pos-recent', $fragments);
                    $state = json_decode($this->terminalSnapshot($response), true, flags: JSON_THROW_ON_ERROR)['data'];
                    $this->assertSame($method === 'addProduct' ? '100.0000' : '200.0000', $state['cartQuote'][0]['total_amount']);
                }
            }
            if ($method === 'checkout') {
                $html = implode('', $response->json('components.0.effects.islandFragments'));
                $this->assertStringContainsString('data-pos-print-receipt', $html);
                $this->assertStringNotContainsString('wire:click="printReceipt"', $html);
                $this->assertStringContainsString('fox-pos-recent', $html);
            }
        }
        $this->assertNull($response->json('components.0.effects.html'));
        $this->assertContains('pos-print-receipt', array_column($response->json('components.0.effects.dispatches'), 'name'));
        $transaction = PosTransaction::firstOrFail();
        [$response] = $this->measureTerminalRequest('openReceipt',
            fn (): TestResponse => $this->terminalCall($response, 'openReceipt', [$transaction->uuid]));
        $fragments = implode('', $response->json('components.0.effects.islandFragments'));
        $this->assertNull($response->json('components.0.effects.html'));
        $this->assertStringContainsString($transaction->salesInvoice->invoice_number, $fragments);
        $this->assertStringNotContainsString('fox-pos-catalog-toolbar', $fragments);
        [$response] = $this->measureTerminalRequest('startNewSale',
            fn (): TestResponse => $this->terminalCall($response, 'startNewSale', [], 'receipt'));
        $state = json_decode($this->terminalSnapshot($response), true, flags: JSON_THROW_ON_ERROR)['data'];
        $this->assertNull($state['receiptUuid']);
        $this->assertNull($response->json('components.0.effects.html'));
        $invoiceNumber = $transaction->salesInvoice->invoice_number;
        DB::transaction(fn () => RequestAuthorizationFacts::duringLockedTransaction(function () use ($transaction, $invoiceNumber): void {
            $invoice = SalesInvoice::query()->whereKey($transaction->sales_invoice_id)->firstOrFail();
            $this->assertSame($invoiceNumber, $invoice->display_reference);
        }));
        $this->assertDatabaseCount('pos_transactions', 1);
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('stock_balances', ['variant_id' => $this->variant->id, 'location_id' => $this->branch->id,
            'quantity_on_hand' => '8.0000', 'quantity_reserved' => '0.0000']);
        app(LocationContext::class)->setFor($this->actor, (int) $this->branch->id);
        $this->assertSame('200.0000', app(TreasuryService::class)->balance($this->actor, $this->cash));
    }

    public function test_partial_cart_updates_refresh_pricing_and_show_stock_errors(): void
    {
        $this->configureSalesPricing($this->variant, '5', '14');
        $terminal = Livewire::test(PosTerminal::class)
            ->call('addProduct', (int) $this->variant->product_id)
            ->assertHasNoErrors()->assertSet('cartQuote.total_amount', '108.3000');

        $this->variant->product->update(['sale_price' => '120']);
        $terminal->call('changeQuantity', (int) $this->variant->id, 1)
            ->assertHasNoErrors()->assertSet('cartQuote.total_amount', '259.9200')
            ->assertSet('cartQuote.discount_amount', '12.0000')->assertSet('cartQuote.tax_amount', '31.9200');

        $terminal->call('setDiscount', (int) $this->variant->id, '')
            ->assertHasNoErrors()->assertSet('cartQuote.total_amount', '273.6000')
            ->assertSet('cart.'.$this->variant->id.'.discount_id', null);
        $discountId = (int) $this->variant->product->discounts()->value('discounts.id');
        $terminal->call('setDiscount', (int) $this->variant->id, (string) $discountId)
            ->assertHasNoErrors()->assertSet('cartQuote.total_amount', '259.9200')
            ->assertSet('cart.'.$this->variant->id.'.discount_id', $discountId);
        $terminal->call('setDiscount', (int) $this->variant->id, null)
            ->assertHasNoErrors()->assertSet('cartQuote.total_amount', '273.6000');
        StockBalance::query()->where('variant_id', $this->variant->id)->where('location_id', $this->branch->id)
            ->update(['quantity_on_hand' => '2', 'quantity_available' => '2']);
        $terminal->call('changeQuantity', (int) $this->variant->id, 1)
            ->assertHasErrors(['cart.'.$this->variant->id.'.quantity']);
        $fragments = implode('', $terminal->effects['islandFragments']);
        $this->assertStringContainsString(e(__('pos.validation.variant_unavailable')), $fragments);
        $this->assertStringNotContainsString('fox-pos-product-card', $fragments);
        $terminal->call('removeFromCart', (int) $this->variant->id)
            ->assertSet('cart', [])->assertSet('cartQuote.total_amount', '0.0000');
        $this->assertDatabaseCount('pos_transactions', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_cart_discount_rejects_invalid_strings_and_unavailable_discounts(): void
    {
        $terminal = Livewire::test(PosTerminal::class)->call('addProduct', (int) $this->variant->product_id);
        $terminal->call('setDiscount', (int) $this->variant->id, 'invalid')
            ->assertHasErrors(['discount_id'])->assertSet('cartQuote.total_amount', '100.0000')
            ->assertSet('cart.'.$this->variant->id.'.discount_id', null);
        $terminal->call('setDiscount', (int) $this->variant->id, '999999999')
            ->assertForbidden();
        $this->assertDatabaseCount('pos_transactions', 0);
    }

    public function test_adding_a_product_uses_the_variant_matching_catalog_size_filters(): void
    {
        $size = Size::factory()->create(['is_active' => true]);
        $variant = ProductVariant::factory()->create(['product_id' => $this->variant->product_id, 'size_id' => $size->id]);
        StockBalance::create(['variant_id' => $variant->id, 'location_id' => $this->branch->id,
            'quantity_on_hand' => '2', 'quantity_reserved' => '0', 'quantity_available' => '2']);

        Livewire::test(PosTerminal::class)->set('sizeId', (int) $size->id)
            ->call('addProduct', (int) $variant->product_id)->assertHasNoErrors()
            ->assertSet('cart', [$variant->id => ['quantity' => 1, 'discount_id' => null]])
            ->assertSet('cartQuote.total_amount', '100.0000');
        $this->assertDatabaseCount('pos_transactions', 0);
    }

    #[TestWith(['inactive-product'])]
    #[TestWith(['inactive-variant'])]
    #[TestWith(['other-branch'])]
    #[TestWith(['wrong-product'])]
    public function test_adding_cart_products_still_rejects_unavailable_variants(string $case): void
    {
        $terminal = Livewire::test(PosTerminal::class);
        match ($case) {
            'inactive-product' => $this->variant->product->update(['is_active' => false]),
            'inactive-variant' => $this->variant->update(['is_active' => false]),
            'other-branch' => StockBalance::query()->where('variant_id', $this->variant->id)
                ->update(['location_id' => Location::create(['name' => 'Other stock branch', 'type' => 'branch', 'is_active' => true])->id]),
            'wrong-product' => $terminal->set('selectedVariantIds.'.$this->variant->product_id,
                (string) ProductVariant::factory()->create()->id),
        };

        $terminal->call('addProduct', (int) $this->variant->product_id)
            ->assertHasErrors(['cart'])->assertSet('cart', []);
        $this->assertDatabaseCount('pos_transactions', 0);
    }

    public function test_pos_request_facts_reauthorize_after_branch_deactivation_and_permission_unmapping(): void
    {
        $request = request();
        RequestAuthorizationFacts::begin($request);
        try {
            $access = app(PosAccess::class);
            $this->assertTrue($access->can($this->actor, PosPermissions::CHECKOUT));
            $access->authorize($this->actor, PosPermissions::CHECKOUT, (int) $this->branch->id);
            DB::table('locations')->where('id', $this->branch->id)->update(['is_active' => false]);
            try {
                $access->authorize($this->actor, PosPermissions::CHECKOUT, (int) $this->branch->id);
                $this->fail('An inactive POS branch must be rejected.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            DB::table('locations')->where('id', $this->branch->id)->update(['is_active' => true]);
            $access->authorize($this->actor, PosPermissions::CHECKOUT, (int) $this->branch->id);
            $module = Module::where('code', 'pos')->firstOrFail();
            $module->permissions()->where('name', PosPermissions::CHECKOUT)->get()->each(fn ($permission) => $module->permissions()->detach($permission));
            $this->assertFalse($access->can($this->actor, PosPermissions::CHECKOUT));
        } finally {
            RequestAuthorizationFacts::end($request);
        }
    }

    public function test_terminal_checkout_renders_receipt_and_starts_another_sale(): void
    {
        $terminal = Livewire::test(PosTerminal::class)->assertOk()
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout')->assertSet('showCheckout', true)
            ->set('cashReceived', '120')->call('checkout')->assertHasNoErrors()
            ->assertSet('showCheckout', false)->assertSet('cart', []);
        $transaction = PosTransaction::firstOrFail();
        $key = $terminal->get('clientTransactionId');
        $terminal->assertSet('receiptUuid', $transaction->uuid);
        $terminal->assertSee(__('pos.receipt.quantity_total'))
            ->assertSee(__('pos.receipt.paid_amount'))
            ->assertSee(__('pos.receipt.line_discount'))
            ->assertSee(__('pos.receipt.order_discount'));
        $receiptHtml = implode('', $terminal->effects['islandFragments']);
        $this->assertStringContainsString($transaction->salesInvoice->invoice_number, $receiptHtml);
        $this->assertStringContainsString('data-pos-print-receipt', $receiptHtml);
        $this->assertStringNotContainsString('class="fox-pos-receipt-product-image"', $receiptHtml);
        $terminal->call('printReceipt')->assertDispatched('pos-print-receipt')
            ->call('startNewSale')->assertSet('receiptUuid', null);
        $this->assertNotSame($key, $terminal->get('clientTransactionId'));
        $terminal->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout')->call('checkout')->assertHasNoErrors();
        $this->assertDatabaseCount('pos_transactions', 2);
        $this->assertDatabaseCount('payments', 2);
    }

    public function test_pos_only_cashier_can_complete_checkout_without_other_module_permissions(): void
    {
        setPermissionsTeamId($this->branch->id);
        $cashier = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $cashier->locations()->attach($this->branch);
        $cashier->givePermissionTo([
            PosPermissions::VIEW,
            PosPermissions::CHECKOUT,
            PosPermissions::RETURNS,
            PosPermissions::SHIFTS_OPEN,
            PosPermissions::SHIFTS_CLOSE,
        ]);

        $devices = app(PosDeviceManagement::class);
        $drawer = TreasuryAccount::factory()->create(['location_id' => $this->branch->id, 'created_by' => $this->actor->id]);
        $device = $devices->register($this->actor, [
            'name' => 'Restricted cashier register',
            'location_id' => (int) $this->branch->id,
        ]);
        $devices->configurePaymentMethod($this->actor, $device, (int) $this->method->id, (int) $drawer->id);
        $this->shift = app(PosShiftService::class)->open(
            $cashier,
            (int) $device->id,
            (int) $drawer->id,
            '0',
            (string) Str::uuid7(),
        );
        $this->actingAs($cashier);

        $this->assertFalse($cashier->can(SalesPermissions::VIEW));
        $this->assertFalse($cashier->can(SalesPermissions::CREATE));
        $this->assertFalse($cashier->can(SalesPermissions::CONFIRM));
        $this->assertFalse($cashier->can(SalesPermissions::DELIVERIES_POST));
        $this->assertFalse($cashier->can(SalesPermissions::INVOICES_CREATE));
        $this->assertFalse($cashier->can(InventoryPermissions::POST));
        $this->assertFalse($cashier->can(PaymentsPermissions::CREATE));
        $this->assertFalse($cashier->can(PaymentsPermissions::POST));
        $this->assertFalse($cashier->can(PaymentsPermissions::ALLOCATE));
        $this->assertFalse($cashier->can(TreasuryPermissions::CREATE));
        $this->assertFalse($cashier->can(TreasuryPermissions::POST));

        Livewire::test(PosTerminal::class)->assertOk()
            ->call('addProduct', (int) $this->variant->product_id)
            ->call('openCheckout')
            ->set('cashReceived', '120')
            ->call('checkout')
            ->assertHasNoErrors()
            ->assertSet('showCheckout', false);

        $transaction = PosTransaction::query()->where('cashier_id', $cashier->id)->firstOrFail();
        $this->assertSame('completed', $transaction->sync_status);
        $this->assertSame('posted', $transaction->salesInvoice->status);
        $this->assertDatabaseHas('sales_deliveries', [
            'sales_order_id' => $transaction->sales_order_id,
            'status' => 'posted',
        ]);
        $this->assertSame('9.0000', StockBalance::query()
            ->where('variant_id', $this->variant->id)
            ->where('location_id', $this->branch->id)
            ->value('quantity_on_hand'));
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('payment_allocations', 1);
        $closed = app(PosShiftService::class)->close($cashier, (int) $this->shift->id, [
            'counted_cash' => '100', 'tender_counts' => [$this->method->id => '100'],
        ], (string) Str::uuid7());
        $this->assertSame('closed', $closed->status);
    }

    public function test_out_of_stock_variant_can_be_requested_without_becoming_saleable(): void
    {
        DB::table('stock_balances')->where('variant_id', $this->variant->id)->where('location_id', $this->branch->id)
            ->update(['quantity_on_hand' => '0.0000', 'quantity_reserved' => '0.0000', 'quantity_available' => '0.0000']);
        $movementCount = DB::table('stock_movements')->count();
        $catalog = app(PosTerminalCatalog::class)->productPage($this->actor, (int) $this->branch->id, [
            'search' => '', 'category_id' => null, 'brand_id' => null, 'size_id' => null, 'color_id' => null,
        ], 1);

        $this->assertSame('0.0000', $catalog['items'][0]['variants'][0]['available']);
        try {
            app(PosTerminalCatalog::class)->cartSelection($this->actor, (int) $this->branch->id, (int) $this->variant->product_id, (int) $this->variant->id);
            $this->fail('An out-of-stock variant must not be added to a sale.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('cart', $exception->errors());
        }

        $manager = User::factory()->create(['is_active' => true]);
        $manager->locations()->attach($this->branch);
        $managerRole = Role::create([
            'name' => 'stock_request_manager',
            'guard_name' => 'web',
            'location_id' => $this->branch->id,
        ]);
        $managerRole->givePermissionTo(InventoryPermissions::REPLENISHMENT_REQUESTS_LIST);
        $manager->assignRole($managerRole);

        $terminal = Livewire::test(PosTerminal::class)->call('openStockRequest', (int) $this->variant->product_id, (int) $this->variant->id)
            ->assertSet('showStockRequest', true)
            ->set('stockRequestQuantity', '3')
            ->set('stockRequestNotes', 'Restock this variant')
            ->call('submitStockRequest')
            ->assertHasNoErrors()
            ->assertSet('showStockRequest', false);
        $this->assertDatabaseCount('pos_stock_replenishment_requests', 1);
        $request = StockReplenishmentRequest::query()->sole();
        $this->assertSame((int) $this->branch->id, (int) $request->location_id);
        $this->assertSame((int) $this->actor->id, (int) $request->requested_by);
        $this->assertSame((int) $this->variant->id, (int) $request->variant_id);
        $this->assertSame('0.0000', $request->available_quantity);
        $this->assertSame('3.0000', $request->requested_quantity);
        $this->assertSame('pending', $request->status);
        $this->assertSame($movementCount, DB::table('stock_movements')->count());
        $this->assertSame(1, $manager->notifications()->count());

        $key = (string) Str::uuid7();
        $first = app(StockReplenishmentRequests::class)->create(
            $this->actor,
            (int) $this->shift->id,
            (int) $this->variant->id,
            '1',
            null,
            $key,
        );
        $replay = app(StockReplenishmentRequests::class)->create(
            $this->actor,
            (int) $this->shift->id,
            (int) $this->variant->id,
            '1',
            null,
            $key,
        );
        $this->assertSame($first->id, $replay->id);
        $this->assertDatabaseCount('pos_stock_replenishment_requests', 2);
        $this->assertSame(2, $manager->notifications()->count());

        app(StockReplenishmentWorkflow::class)->approve($this->actor, (int) $request->id, '3');
        $this->assertDatabaseHas('pos_stock_replenishment_requests', ['id' => $request->id, 'status' => 'approved']);
    }

    #[TestWith(['2.1'])]
    #[TestWith(['1.0004'])]
    public function test_stock_replenishment_request_rejects_fractional_quantities(string $quantity): void
    {
        try {
            app(StockReplenishmentRequests::class)->create(
                $this->actor,
                (int) $this->shift->id,
                (int) $this->variant->id,
                $quantity,
                null,
                (string) Str::uuid7(),
            );

            $this->fail('A fractional stock replenishment quantity was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('requested_quantity', $exception->errors());
        }

        $this->assertDatabaseCount('pos_stock_replenishment_requests', 0);
    }
}
