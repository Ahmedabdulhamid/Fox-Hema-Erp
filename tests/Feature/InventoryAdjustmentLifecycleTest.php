<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Models\Module;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\InventoryAdjustmentDrafts;
use App\Modules\Inventory\Services\InventoryAdjustmentLifecycle;
use App\Modules\InventoryCosting\Models\FifoLayer;
use App\Modules\InventoryCosting\Models\FifoLayerConsumption;
use App\Modules\InventoryCosting\Models\InventoryCostEntry;
use App\Modules\InventoryCosting\Models\InventoryCostState;
use App\Modules\InventoryCosting\Models\InventoryStandardCost;
use App\Modules\InventoryCosting\Models\InventoryStandardCostRevision;
use App\Modules\InventoryCosting\Models\InventoryValuationSetting;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InventoryTestSetup;
use Tests\TestCase;

class InventoryAdjustmentLifecycleTest extends TestCase
{
    use InventoryTestSetup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
        $this->artisan('migrate', ['--path' => [
            'app/Modules/InventoryCosting/Database/Migrations',
            'database/migrations/2026_12_06_053730_add_lifecycle_to_inventory_adjustment_drafts_table.php',
        ], '--force' => true])->assertExitCode(0);
        Module::where('code', 'inventory_costing')->update(['is_active' => true]);
    }

    public function test_new_draft_gets_an_adj_number_and_can_be_edited_and_cancelled_with_audit_metadata(): void
    {
        $adjustment = $this->draft('10');
        $this->assertStringContainsString('-ADJ-', $adjustment->display_reference);

        $service = app(InventoryAdjustmentLifecycle::class);
        $service->update($this->actor, $adjustment, ['physical_quantity' => '9', 'reason' => 'Second count', 'notes' => 'Shelf recounted']);
        $this->assertDatabaseHas('inventory_adjustment_drafts', ['id' => $adjustment->id, 'physical_quantity' => '9.0000', 'updated_by' => $this->actor->id]);
        $service->cancel($this->actor, $adjustment->fresh(), 'Count withdrawn');
        $this->assertDatabaseHas('inventory_adjustment_drafts', ['id' => $adjustment->id, 'status' => 'cancelled', 'cancelled_by' => $this->actor->id, 'cancellation_reason' => 'Count withdrawn']);
    }

    public function test_zero_variance_post_is_atomic_idempotent_and_reversible_without_stock_or_cost_entries(): void
    {
        $adjustment = $this->draft('10');
        $service = app(InventoryAdjustmentLifecycle::class);
        $posted = $service->post($this->actor, $adjustment);
        $this->assertSame($posted->id, $service->post($this->actor, $posted)->id);
        $this->assertDatabaseHas('inventory_adjustment_drafts', ['id' => $adjustment->id, 'status' => 'posted', 'posted_by' => $this->actor->id]);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_cost_entries', 0);
        $service->reverse($this->actor, $posted->fresh(), 'No-count document reversed');
        $this->assertDatabaseHas('inventory_adjustment_drafts', ['id' => $adjustment->id, 'status' => 'reversed', 'reversed_by' => $this->actor->id, 'reversal_reason' => 'No-count document reversed']);
    }

    public function test_standard_adjustment_uses_current_cost_and_reversal_restores_quantity_and_value(): void
    {
        $this->valuation('standard', '200.0000', '20.000000');
        $standard = InventoryStandardCost::factory()->create(['variant_id' => $this->variant->id, 'standard_cost' => '20']);
        InventoryStandardCostRevision::factory()->create(['standard_cost_id' => $standard->id, 'new_cost' => '20', 'effective_at' => now()->subMinute()]);
        $adjustment = $this->draft('9');
        $posted = app(InventoryAdjustmentLifecycle::class)->post($this->actor, $adjustment);
        $entry = InventoryCostEntry::where('stock_movement_id', $posted->stock_movement_id)->firstOrFail();
        $this->assertSame('-1.0000', $entry->quantity);
        $this->assertSame('20.000000', $entry->unit_cost);
        $this->assertSame('-20.0000', $entry->total_cost);

        $reversed = app(InventoryAdjustmentLifecycle::class)->reverse($this->actor, $posted, 'Count corrected');
        $this->assertSame('10.0000', $this->balance()->quantity_on_hand);
        $this->assertSame('200.0000', InventoryCostState::where('variant_id', $this->variant->id)->firstOrFail()->total_value);
        $this->assertDatabaseHas('inventory_cost_entries', ['stock_movement_id' => $reversed->reversal_stock_movement_id, 'reverses_cost_entry_id' => $entry->id]);
    }

    public function test_standard_positive_and_negative_adjustments_update_stock_and_valuation_together(): void
    {
        $this->valuation('standard', '30.0000', '10.000000', '3');
        $standard = InventoryStandardCost::factory()->create(['variant_id' => $this->variant->id, 'standard_cost' => '10']);
        InventoryStandardCostRevision::factory()->create(['standard_cost_id' => $standard->id, 'new_cost' => '10', 'effective_at' => now()->subMinute()]);

        $posted = app(InventoryAdjustmentLifecycle::class)->post(
            $this->actor,
            $this->draft('2', observed: '3', reserved: '0'),
        );

        $entry = InventoryCostEntry::where('stock_movement_id', $posted->stock_movement_id)->firstOrFail();
        $this->assertSame('-1.0000', $entry->quantity);
        $this->assertSame('-10.0000', $entry->total_cost);
        $this->assertSame('2.0000', $this->balance()->quantity_on_hand);
        $this->assertDatabaseHas('inventory_cost_states', [
            'variant_id' => $this->variant->id,
            'location_id' => $this->location->id,
            'on_hand_qty' => '2.0000',
            'total_value' => '20.0000',
        ]);

        $restocked = app(InventoryAdjustmentLifecycle::class)->post(
            $this->actor,
            $this->draft('3', observed: '2', reserved: '0'),
        );

        $restockEntry = InventoryCostEntry::where('stock_movement_id', $restocked->stock_movement_id)->firstOrFail();
        $this->assertSame('1.0000', $restockEntry->quantity);
        $this->assertSame('10.0000', $restockEntry->total_cost);
        $this->assertSame('3.0000', $this->balance()->quantity_on_hand);
        $this->assertDatabaseHas('inventory_cost_states', [
            'variant_id' => $this->variant->id,
            'location_id' => $this->location->id,
            'on_hand_qty' => '3.0000',
            'total_value' => '30.0000',
        ]);
    }

    public function test_avco_positive_uses_current_average_and_requires_explicit_cost_when_no_average_exists(): void
    {
        $this->valuation('avco', '150.0000', '15.000000');
        $posted = app(InventoryAdjustmentLifecycle::class)->post($this->actor, $this->draft('12', acquisitionCost: '99'));
        $this->assertDatabaseHas('inventory_cost_entries', ['stock_movement_id' => $posted->stock_movement_id, 'unit_cost' => '15.000000', 'total_cost' => '30.0000']);
        $issue = app(InventoryAdjustmentLifecycle::class)->post($this->actor, $this->draft('11', observed: '12'));
        $this->assertDatabaseHas('inventory_cost_entries', ['stock_movement_id' => $issue->stock_movement_id, 'unit_cost' => '15.000000', 'total_cost' => '-15.0000']);

        $other = $this->variant->replicate()->fill(['sku' => 'ADJ-AVCO-EMPTY']);
        $other->save();
        $this->variant = $other;
        $missing = $this->draft('2', observed: '0', reserved: '0');
        $this->rejectInventory(fn () => app(InventoryAdjustmentLifecycle::class)->post($this->actor, $missing));
        $missing = app(InventoryAdjustmentLifecycle::class)->update($this->actor, $missing, [
            'physical_quantity' => '2', 'acquisition_unit_cost' => '7', 'reason' => 'Opening count', 'notes' => null,
        ]);
        $posted = app(InventoryAdjustmentLifecycle::class)->post($this->actor, $missing);
        $this->assertDatabaseHas('inventory_cost_entries', ['stock_movement_id' => $posted->stock_movement_id, 'unit_cost' => '7.000000', 'total_cost' => '14.0000']);
    }

    public function test_avco_rejects_inconsistent_positive_and_zero_stock_cost_states_without_side_effects(): void
    {
        $this->valuation('avco', '150.0000', '14.999999');
        $adjustment = $this->draft('11');
        $this->rejectInventory(fn () => app(InventoryAdjustmentLifecycle::class)->post($this->actor, $adjustment));
        $this->assertDatabaseHas('inventory_adjustment_drafts', ['id' => $adjustment->id, 'status' => 'draft']);
        $this->assertDatabaseCount('stock_movements', 0);

        InventoryCostState::where('variant_id', $this->variant->id)->update([
            'on_hand_qty' => '0.0000', 'total_value' => '0.0000', 'avg_cost' => '1.000000',
        ]);
        $zero = $this->draft('1', observed: '0', reserved: '0', acquisitionCost: '5');
        $this->rejectInventory(fn () => app(InventoryAdjustmentLifecycle::class)->post($this->actor, $zero));
        $this->assertDatabaseHas('inventory_adjustment_drafts', ['id' => $zero->id, 'status' => 'draft']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_avco_accepts_an_average_rounded_to_six_decimal_places(): void
    {
        $this->valuation('avco', '1.0000', '0.333333', '3');
        $posted = app(InventoryAdjustmentLifecycle::class)->post($this->actor, $this->draft('4', observed: '3', reserved: '0'));

        $this->assertDatabaseHas('inventory_cost_entries', [
            'stock_movement_id' => $posted->stock_movement_id,
            'unit_cost' => '0.333333',
            'total_cost' => '0.3333',
        ]);
    }

    public function test_fifo_positive_creates_acquisition_layer_and_negative_consumes_it_in_order(): void
    {
        $this->valuation('fifo', '0.0000', '0.000000', '0');
        $receipt = app(InventoryAdjustmentLifecycle::class)->post($this->actor, $this->draft('5', observed: '0', reserved: '0', acquisitionCost: '12'));
        $layer = FifoLayer::where('stock_movement_id', $receipt->stock_movement_id)->firstOrFail();
        $this->assertSame('5.0000', $layer->remaining_qty);
        $this->assertSame('12.000000', $layer->unit_cost);

        $issue = app(InventoryAdjustmentLifecycle::class)->post($this->actor, $this->draft('2', observed: '5', reserved: '0'));
        $entry = InventoryCostEntry::where('stock_movement_id', $issue->stock_movement_id)->firstOrFail();
        $this->assertSame('-36.0000', $entry->total_cost);
        $this->assertSame('2.0000', $layer->fresh()->remaining_qty);
        $this->assertSame('3.0000', FifoLayerConsumption::where('cost_entry_id', $entry->id)->firstOrFail()->quantity);
    }

    public function test_reversal_fails_closed_after_a_subsequent_valued_adjustment(): void
    {
        $this->valuation('avco', '150.0000', '15.000000');
        $first = app(InventoryAdjustmentLifecycle::class)->post($this->actor, $this->draft('11'));
        app(InventoryAdjustmentLifecycle::class)->post($this->actor, $this->draft('12', observed: '11'));

        $this->expectException(ValidationException::class);
        app(InventoryAdjustmentLifecycle::class)->reverse($this->actor, $first, 'Late reversal');
    }

    public function test_post_rejects_a_stale_balance_snapshot(): void
    {
        $adjustment = $this->draft('10');
        $this->balance()->update(['quantity_on_hand' => '11', 'quantity_available' => '8']);
        $this->expectException(ValidationException::class);
        app(InventoryAdjustmentLifecycle::class)->post($this->actor, $adjustment);
    }

    private function draft(string $physicalQuantity, string $observed = '10', string $reserved = '3', ?string $acquisitionCost = null): InventoryAdjustment
    {
        StockBalance::updateOrCreate(['variant_id' => $this->variant->id, 'location_id' => $this->location->id], [
            'quantity_on_hand' => $observed,
            'quantity_reserved' => $reserved,
            'quantity_available' => (string) ((int) $observed - (int) $reserved),
        ]);
        $uuid = (string) Str::uuid7();
        app(InventoryAdjustmentDrafts::class)->save($this->actor, [
            'uuid' => $uuid, 'variant_id' => $this->variant->id, 'location_id' => $this->location->id,
            'observed_on_hand' => $observed, 'observed_reserved' => $reserved, 'physical_quantity' => $physicalQuantity,
            'acquisition_unit_cost' => $acquisitionCost,
            'reason' => 'Physical count', 'notes' => null,
        ]);

        return InventoryAdjustment::where('uuid', $uuid)->firstOrFail();
    }

    private function valuation(string $method, string $value, string $average, string $quantity = '10'): void
    {
        InventoryValuationSetting::create(['category_id' => $this->variant->product->category_id, 'costing_method' => $method]);
        InventoryCostState::create([
            'variant_id' => $this->variant->id,
            'location_id' => $this->location->id,
            'on_hand_qty' => $quantity,
            'total_value' => $value,
            'avg_cost' => $average,
        ]);
    }
}
