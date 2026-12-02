<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\ModuleRegistry;
use App\Modules\Inventory\Filament\Resources\StockReplenishmentRequests\Pages\ListStockReplenishmentRequests;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Inventory\Services\StockReplenishmentFulfillment;
use App\Modules\Inventory\Services\StockReplenishmentWorkflow;
use App\Modules\POS\Models\StockReplenishmentRequest;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\StockTransfer\Models\StockTransfer;
use App\Modules\StockTransfer\Models\StockTransferItem;
use App\Modules\StockTransfer\Models\StockTransferReceipt;
use App\Modules\StockTransfer\Models\StockTransferReceiptItem;
use App\Modules\StockTransfer\Models\StockTransferShipment;
use App\Modules\StockTransfer\Models\StockTransferShipmentItem;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class StockReplenishmentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private Location $branch;

    private Location $otherBranch;

    private Location $warehouse;

    private User $inventoryUser;

    private User $cashier;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();
        app(ModuleRegistry::class)->register();
        Module::query()->whereIn('code', ['inventory', 'pos', 'products', 'stock_transfers'])->update(['is_active' => true]);

        $this->branch = Location::create(['name' => 'Requesting branch', 'type' => 'branch', 'is_active' => true]);
        $this->otherBranch = Location::create(['name' => 'Other branch', 'type' => 'branch', 'is_active' => true]);
        $this->warehouse = Location::create(['name' => 'Source warehouse', 'type' => 'warehouse', 'is_active' => true]);
        $this->inventoryUser = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $this->cashier = User::factory()->create(['is_active' => true, 'must_change_password' => false]);
        $this->inventoryUser->locations()->attach([$this->branch->id, $this->warehouse->id]);
        $this->cashier->locations()->attach($this->branch);
        setPermissionsTeamId($this->branch->id);
        $this->inventoryUser->givePermissionTo(InventoryPermissions::all());
        $this->variant = ProductVariant::factory()->create();
    }

    public function test_approval_is_audited_notifies_the_cashier_and_does_not_mutate_inventory(): void
    {
        $request = $this->pendingRequest();
        $balanceCount = DB::table('stock_balances')->count();
        $movementCount = DB::table('stock_movements')->count();

        $approved = app(StockReplenishmentWorkflow::class)->approve($this->inventoryUser, (int) $request->id, '3', 'Approved for transfer');

        $this->assertSame('approved', $approved->status);
        $this->assertSame('3.0000', $approved->approved_quantity);
        $this->assertSame($this->inventoryUser->id, $approved->approved_by);
        $this->assertNotNull($approved->approved_at);
        $this->assertSame('Approved for transfer', $approved->approval_notes);
        $this->assertSame($balanceCount, DB::table('stock_balances')->count());
        $this->assertSame($movementCount, DB::table('stock_movements')->count());
        $this->assertSame(1, $this->cashier->notifications()->count());

        $this->expectException(ValidationException::class);
        app(StockReplenishmentWorkflow::class)->approve($this->inventoryUser, (int) $request->id, '3');
    }

    public function test_approval_action_modal_mounts_successfully_in_livewire(): void
    {
        $request = $this->pendingRequest();
        $this->actingAs($this->inventoryUser);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListStockReplenishmentRequests::class)
            ->mountTableAction('approve', $request)
            ->assertSuccessful()
            ->assertActionMounted('approve');
    }

    public function test_requester_is_visible_request_date_is_toggleable_and_creator_is_shown(): void
    {
        $request = $this->pendingRequest();
        $this->actingAs($this->inventoryUser);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::test(ListStockReplenishmentRequests::class)
            ->assertTableColumnExists('requestedBy.name', fn (TextColumn $column): bool => ! $column->isToggledHiddenByDefault())
            ->assertTableColumnExists('requested_at', fn (TextColumn $column): bool => $column->isToggledHiddenByDefault())
            ->assertTableColumnStateSet('requestedBy.name', $this->cashier->name, $request);

        $this->assertSame(
            __('pos.stock_requests.column_visibility'),
            $component->instance()->getTable()->getColumnManagerTriggerAction()->getLabel(),
        );
    }

    public function test_rejection_requires_a_reason_and_cannot_be_processed_twice(): void
    {
        $request = $this->pendingRequest();

        try {
            app(StockReplenishmentWorkflow::class)->reject($this->inventoryUser, (int) $request->id, '');
            $this->fail('A blank rejection reason was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reason', $exception->errors());
        }

        $rejected = app(StockReplenishmentWorkflow::class)->reject($this->inventoryUser, (int) $request->id, 'Warehouse allocation unavailable');
        $this->assertSame('rejected', $rejected->status);
        $this->assertSame($this->inventoryUser->id, $rejected->rejected_by);
        $this->assertSame('Warehouse allocation unavailable', $rejected->rejection_reason);
        $this->assertNotNull($rejected->rejected_at);

        $this->expectException(ValidationException::class);
        app(StockReplenishmentWorkflow::class)->reject($this->inventoryUser, (int) $request->id, 'Second rejection');
    }

    public function test_backend_permissions_and_location_scope_are_enforced(): void
    {
        $request = $this->pendingRequest();
        $viewOnly = User::factory()->create(['is_active' => true]);
        $viewOnly->locations()->attach($this->branch);
        setPermissionsTeamId($this->branch->id);
        $viewOnly->givePermissionTo([
            InventoryPermissions::REPLENISHMENT_REQUESTS_LIST,
            InventoryPermissions::REPLENISHMENT_REQUESTS_VIEW,
        ]);

        try {
            app(StockReplenishmentWorkflow::class)->approve($viewOnly, (int) $request->id, '2');
            $this->fail('A view-only inventory user approved a request.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $crossBranch = $this->pendingRequest($this->otherBranch);
        try {
            app(StockReplenishmentWorkflow::class)->approve($this->inventoryUser, (int) $crossBranch->id, '2');
            $this->fail('A request outside the active location scope was approved.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_only_posted_linked_transfer_receipts_fulfill_the_approved_quantity(): void
    {
        $request = app(StockReplenishmentWorkflow::class)->approve($this->inventoryUser, (int) $this->pendingRequest()->id, '3');
        $firstTransfer = $this->linkedTransfer($request, '2', 'posted');

        DB::transaction(fn () => app(StockReplenishmentFulfillment::class)->reconcileTransfer($firstTransfer));
        $this->assertSame('approved', $request->fresh()->status);

        $draftTransfer = $this->linkedTransfer($request, '5', 'draft');
        DB::transaction(fn () => app(StockReplenishmentFulfillment::class)->reconcileTransfer($draftTransfer));
        $this->assertSame('approved', $request->fresh()->status);

        $finalTransfer = $this->linkedTransfer($request, '1', 'posted');
        DB::transaction(fn () => app(StockReplenishmentFulfillment::class)->reconcileTransfer($finalTransfer));
        $this->assertSame('fulfilled', $request->fresh()->status);
        $this->assertNotNull($request->fresh()->fulfilled_at);
    }

    private function pendingRequest(?Location $location = null): StockReplenishmentRequest
    {
        return StockReplenishmentRequest::query()->create([
            'location_id' => ($location ?? $this->branch)->id,
            'variant_id' => $this->variant->id,
            'requested_by' => $this->cashier->id,
            'idempotency_key' => fake()->unique()->uuid(),
            'product_name' => $this->variant->product->name,
            'available_quantity' => '0',
            'requested_quantity' => '5',
            'requested_at' => now(),
            'status' => 'pending',
        ]);
    }

    private function linkedTransfer(StockReplenishmentRequest $request, string $quantity, string $receiptStatus): StockTransfer
    {
        $transfer = StockTransfer::factory()->create([
            'from_location_id' => $this->warehouse->id,
            'to_location_id' => $this->branch->id,
            'created_by' => $this->inventoryUser->id,
            'status' => $receiptStatus === 'posted' ? 'received' : 'in_transit',
        ]);
        $item = StockTransferItem::query()->create([
            'stock_transfer_id' => $transfer->id,
            'variant_id' => $this->variant->id,
            'requested_quantity' => $quantity,
        ]);
        $shipment = StockTransferShipment::query()->create([
            'shipment_number' => fake()->unique()->uuid(),
            'stock_transfer_id' => $transfer->id,
            'status' => 'dispatched',
            'created_by' => $this->inventoryUser->id,
        ]);
        $shipmentItem = StockTransferShipmentItem::query()->create([
            'stock_transfer_id' => $transfer->id,
            'stock_transfer_shipment_id' => $shipment->id,
            'stock_transfer_item_id' => $item->id,
            'shipped_quantity' => $quantity,
        ]);
        $receipt = StockTransferReceipt::query()->create([
            'receipt_number' => fake()->unique()->uuid(),
            'stock_transfer_id' => $transfer->id,
            'stock_transfer_shipment_id' => $shipment->id,
            'status' => $receiptStatus,
            'created_by' => $this->inventoryUser->id,
        ]);
        StockTransferReceiptItem::query()->create([
            'stock_transfer_receipt_id' => $receipt->id,
            'stock_transfer_shipment_id' => $shipment->id,
            'stock_transfer_shipment_item_id' => $shipmentItem->id,
            'received_quantity' => $quantity,
            'damaged_quantity' => '0',
        ]);
        DB::table('stock_replenishment_request_transfers')->insert([
            'stock_replenishment_request_id' => $request->id,
            'stock_transfer_id' => $transfer->id,
            'linked_by' => $this->inventoryUser->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $transfer;
    }
}
