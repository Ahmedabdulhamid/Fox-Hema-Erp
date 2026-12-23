<?php

namespace Tests\Feature;

use App\Filament\ReadModelCache;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\Inventory\Filament\Pages\ProductInventory;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\BulkInventoryAdjustments;
use App\Modules\Inventory\Services\InventoryAdjustmentLifecycle;
use App\Modules\Inventory\Services\ProductInventoryMetadata;
use App\Modules\InventoryCosting\Models\InventoryCostEntry;
use App\Modules\InventoryCosting\Models\InventoryCostState;
use App\Modules\InventoryCosting\Models\InventoryStandardCost;
use App\Modules\InventoryCosting\Models\InventoryStandardCostRevision;
use App\Modules\InventoryCosting\Models\InventoryValuationSetting;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\ProductImage;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use Filament\Notifications\Notification;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Process\Process;
use Tests\Concerns\InventoryTestSetup;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\TestCase;

class ProductInventoryBulkTest extends TestCase
{
    use InventoryTestSetup;
    use UsesIsolatedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['read_cache.enabled' => false]);
        $this->setUpInventory();
        $this->withoutVite();
        Module::where('code', 'inventory_costing')->update(['is_active' => true]);
    }

    public function test_single_variant_adjustment_remains_available(): void
    {
        $this->stock($this->variant);
        $this->page()->callAction('saveAdjustment', data: ['physical_quantity' => '8', 'reason' => 'Count', 'notes' => 'Shelf'])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('inventory_adjustment_drafts', ['variant_id' => $this->variant->id, 'physical_quantity' => '8', 'batch_uuid' => null, 'notes' => 'Shelf']);
        $this->assertSame('10.0000', $this->balance()->quantity_on_hand);
    }

    public function test_apply_all_keeps_other_colors_overrides_and_exclusions_and_previews_exact_decimals(): void
    {
        $script = <<<'JS'
const fs = require('node:fs');
const assert = require('node:assert/strict');
const view = fs.readFileSync('resources/views/inventory/bulk-adjustment.blade.php', 'utf8');
const source = view.match(/x-data="([\s\S]*?)"\s+x-init=/)[1];
const executableSource = source
    .replace('@js($bulkCostRequirements)', JSON.stringify({1: true, 2: true, 3: true, 4: true}))
    .replace('@js($bulkColorOptions)', JSON.stringify([{id: '1', label: 'Blue', hex: '#0000ff'}, {id: '2', label: 'Green', hex: '#008000'}]));
const entries = {
    1: {color: '1', selected: true, physical_quantity: '10', on_hand: '10.0000', acquisition_unit_cost: null},
    2: {color: '1', selected: true, physical_quantity: '10', on_hand: '10.0000', acquisition_unit_cost: null},
    3: {color: '1', selected: false, physical_quantity: '10', on_hand: '10.0000', acquisition_unit_cost: null},
    4: {color: '2', selected: true, physical_quantity: '10', on_hand: '10.0000', acquisition_unit_cost: null},
};
const editor = new Function('$wire', 'return (' + executableSource + ')')({entangle: () => entries});
editor.color = '1'; editor.common = '7'; editor.applyAll();
assert.deepEqual(Object.values(entries).map(row => row.physical_quantity), ['7', '7', '10', '10']);
assert.deepEqual(editor.totals(), {current: '30', physical: '24', difference: '-6', tone: 'negative'});
entries[2].physical_quantity = '9';
editor.color = '2'; editor.common = '4'; editor.applyAll();
assert.deepEqual(Object.values(entries).map(row => row.physical_quantity), ['7', '9', '10', '4']);
assert.equal(editor.difference('1000', '1500.5000'), '-500.5');
assert.equal(editor.difference('99999999999999', '99999999999998.9999'), '+0.0001');
editor.color = '1'; editor.common = '0'; editor.applyAll();
assert.deepEqual(Object.values(entries).map(row => row.physical_quantity), ['0', '0', '10', '4']);
assert.equal(editor.difference('0', '0.0000'), '0');
editor.common = '-1'; editor.applyAll();
assert.equal(entries[4].physical_quantity, '4');
editor.common = '1.5'; editor.applyAll();
assert.equal(entries[1].physical_quantity, '0');
editor.color = '1'; editor.common = '12'; editor.applyAll();
editor.commonCost = '2.5'; editor.applyCostAll();
assert.equal(entries[1].acquisition_unit_cost, '2.5');
assert.equal(entries[2].acquisition_unit_cost, '2.5');
assert.equal(entries[3].acquisition_unit_cost, null);
assert.equal(entries[4].acquisition_unit_cost, null);
entries[1].acquisition_unit_cost = '3.75';
assert.equal(entries[1].acquisition_unit_cost, '3.75');
assert.equal(entries[2].acquisition_unit_cost, '2.5');
editor.color = '2'; editor.common = '14'; editor.applyAll();
editor.commonCost = '4.5'; editor.applyCostAll();
assert.equal(entries[4].acquisition_unit_cost, '4.5');
console.log('passed');
JS;
        $process = new Process(['node', '-e', $script], base_path());
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame('passed', trim($process->getOutput()));
    }

    public function test_bulk_action_opens_a_filament_slide_over_for_the_product_and_location(): void
    {
        $this->page()->mountAction('bulkAdjustment')
            ->assertHasNoErrors()
            ->assertSee($this->variant->product->name)
            ->assertSee($this->location->name)
            ->assertSee(__('inventory.bulk.common_quantity'))
            ->assertSee(__('inventory.bulk.total_difference'))
            ->assertDontSee('wire:confirm')
            ->assertDontSee('window.confirm');
    }

    public function test_missing_reason_is_localized_and_blocks_confirmation_without_losing_entries(): void
    {
        $this->stock($this->variant);
        $variantId = $this->variant->id;
        $page = $this->page()->mountAction('bulkAdjustment')
            ->set('bulkEntries.'.$variantId.'.physical_quantity', '20')
            ->set('bulkReason', '')
            ->call('postBulkAdjustment')
            ->assertHasErrors(['bulkReason'])
            ->assertSee(__('inventory.bulk.reason_required'))
            ->assertSet('bulkEntries.'.$variantId.'.physical_quantity', '20')
            ->assertSet('bulkEntries.'.$variantId.'.selected', true)
            ->assertSet('mountedActions.0.name', 'bulkAdjustment');

        $this->assertSame('The adjustment reason is required.', Lang::get('inventory.bulk.reason_required', [], 'en'));
        $this->assertSame('يجب إدخال سبب التسوية.', Lang::get('inventory.bulk.reason_required', [], 'ar'));
        $this->assertDatabaseCount('inventory_adjustment_drafts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertCount(1, $page->get('mountedActions'));
    }

    public function test_canceling_filament_post_confirmation_preserves_all_bulk_form_state(): void
    {
        $this->stock($this->variant);
        $variantId = $this->variant->id;
        $page = $this->page()->mountAction('bulkAdjustment')
            ->set('bulkEntries.'.$variantId.'.physical_quantity', '20')
            ->set('bulkEntries.'.$variantId.'.acquisition_unit_cost', '3')
            ->set('bulkReason', 'Count')
            ->set('bulkNotes', 'Shelf')
            ->call('postBulkAdjustment')
            ->assertSet('mountedActions.1.name', 'confirmBulkPost')
            ->assertSee(__('inventory.bulk.confirm_heading'))
            ->assertSee(__('inventory.bulk.confirm_description'))
            ->assertSee(__('inventory.bulk.changed_variants'))
            ->assertSee($this->variant->product->name)
            ->assertSee($this->location->name);

        $page->unmountAction(false)
            ->assertSet('mountedActions.0.name', 'bulkAdjustment')
            ->assertSet('bulkEntries.'.$variantId.'.physical_quantity', '20')
            ->assertSet('bulkEntries.'.$variantId.'.acquisition_unit_cost', '3')
            ->assertSet('bulkEntries.'.$variantId.'.selected', true)
            ->assertSet('bulkReason', 'Count')
            ->assertSet('bulkNotes', 'Shelf');

        $this->assertDatabaseCount('inventory_adjustment_drafts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_cost_inputs_use_existing_fifo_and_avco_acquisition_cost_requirements(): void
    {
        [$first, $second] = $this->variants();
        InventoryValuationSetting::query()->update(['costing_method' => 'avco']);
        StockBalance::where('variant_id', $first->id)->update([
            'quantity_on_hand' => '0',
            'quantity_reserved' => '0',
            'quantity_available' => '0',
        ]);
        InventoryCostState::where('variant_id', $first->id)->update([
            'on_hand_qty' => '0',
            'total_value' => '0',
            'avg_cost' => '0',
        ]);

        $requirements = $this->page()->mountAction('bulkAdjustment')->get('bulkCostRequirements');

        $this->assertTrue($requirements[$first->id]);
        $this->assertFalse($requirements[$second->id]);
        InventoryValuationSetting::query()->update(['costing_method' => 'fifo']);
        $fifoRequirements = $this->page()->mountAction('bulkAdjustment')->get('bulkCostRequirements');
        $this->assertTrue($fifoRequirements[$first->id]);
        $this->assertTrue($fifoRequirements[$second->id]);
    }

    public function test_missing_required_cost_is_attached_to_the_cost_field_before_confirmation(): void
    {
        [$first, $second, $third] = $this->variants();
        InventoryValuationSetting::query()->update(['costing_method' => 'fifo']);
        $page = $this->page()->mountAction('bulkAdjustment')
            ->set('bulkEntries.'.$first->id.'.physical_quantity', '12')
            ->set('bulkEntries.'.$second->id.'.selected', false)
            ->set('bulkEntries.'.$third->id.'.selected', false)
            ->set('bulkReason', 'Count')
            ->call('postBulkAdjustment')
            ->assertHasErrors(['bulkEntries.'.$first->id.'.acquisition_unit_cost'])
            ->assertSee(__('inventory.adjustments.validation.acquisition_cost_required'))
            ->assertSet('mountedActions.0.name', 'bulkAdjustment');

        $this->assertCount(1, $page->get('mountedActions'));
        $this->assertDatabaseCount('inventory_adjustment_drafts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_negative_and_unchanged_fifo_lines_do_not_require_acquisition_cost(): void
    {
        [$first, $second, $third] = $this->variants();
        InventoryValuationSetting::query()->update(['costing_method' => 'fifo']);
        $page = $this->page()->mountAction('bulkAdjustment')
            ->set('bulkEntries.'.$first->id.'.physical_quantity', '8')
            ->set('bulkEntries.'.$second->id.'.selected', true)
            ->set('bulkEntries.'.$third->id.'.selected', false)
            ->set('bulkReason', 'Count')
            ->call('postBulkAdjustment')
            ->assertHasNoErrors()
            ->assertSet('mountedActions.1.name', 'confirmBulkPost');

        $this->assertDatabaseCount('inventory_adjustment_drafts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_cancel_closes_the_bulk_modal_and_discards_unsaved_counts(): void
    {
        $this->stock($this->variant);
        $variantId = $this->variant->id;
        $page = $this->page()->mountAction('bulkAdjustment')
            ->set('bulkEntries.'.$variantId.'.physical_quantity', '20')
            ->call('cancelBulkAdjustment')
            ->assertSet('bulkSnapshot', [])
            ->assertSet('bulkEntries', []);

        $page->mountAction('bulkAdjustment')->assertSet('bulkEntries.'.$variantId.'.physical_quantity', '10');
        $this->assertDatabaseCount('inventory_adjustment_drafts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_bulk_adjustment_accepts_zero_and_rejects_negative_or_fractional_counts(): void
    {
        $variants = $this->variants();
        $variant = $variants[0];
        StockBalance::where('variant_id', $variant->id)->update([
            'quantity_on_hand' => '0',
            'quantity_reserved' => '0',
            'quantity_available' => '0',
        ]);
        [$snapshot, $entries] = $this->payload($variants);
        foreach (array_slice($variants, 1) as $otherVariant) {
            $entries[$otherVariant->id]['selected'] = false;
        }
        $snapshot['lines'][$variant->id]['observed_on_hand'] = '0.0000';
        $snapshot['lines'][$variant->id]['observed_reserved'] = '0.0000';
        $entries[$variant->id]['physical_quantity'] = '0';

        app(BulkInventoryAdjustments::class)->save($this->actor, $snapshot, $entries, 'Zero count', null, false);

        $this->assertDatabaseHas('inventory_adjustment_drafts', ['variant_id' => $variant->id, 'physical_quantity' => '0']);
        $this->assertSame('0.0000', $this->balance()->quantity_on_hand);
        $this->assertDatabaseCount('stock_movements', 0);

        foreach (['-1', '1.5'] as $invalidQuantity) {
            $invalidSnapshot = $snapshot;
            $invalidSnapshot['uuid'] = (string) Str::uuid7();
            $invalidSnapshot['lines'][$variant->id]['uuid'] = (string) Str::uuid7();
            $invalidEntries = $entries;
            $invalidEntries[$variant->id]['physical_quantity'] = $invalidQuantity;

            $this->rejectInventory(fn () => app(BulkInventoryAdjustments::class)->save(
                $this->actor,
                $invalidSnapshot,
                $invalidEntries,
                'Invalid count',
                null,
                false,
            ));
        }

        $this->assertSame(1, InventoryAdjustment::where('status', 'draft')->count());
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_bulk_action_posts_from_the_page_and_prevents_tampered_variant_entries(): void
    {
        $variants = $this->variants();
        $page = $this->page()->mountAction('bulkAdjustment');
        foreach ($variants as $variant) {
            $page->set('bulkEntries.'.$variant->id.'.physical_quantity', '8');
        }
        $page->set('bulkReason', 'Page count')->call('postBulkAdjustment')->assertSet('mountedActions.1.name', 'confirmBulkPost');
        $page->call('callMountedAction')
            ->assertHasNoErrors()
            ->assertNotified(Notification::make()->success()
                ->title(__('inventory.adjustments.ui.posted'))
                ->body(__('inventory.adjustments.ui.bulk_posted_summary', ['count' => count($variants)])))
            ->assertSet('bulkSnapshot', []);
        $this->assertSame(3, InventoryAdjustment::where('status', 'posted')->count());
        $this->assertDatabaseCount('stock_movements', 3);

        $other = ProductVariant::factory()->create();
        $this->page()->mountAction('bulkAdjustment')->set('bulkEntries.'.$other->id, ['selected' => true, 'physical_quantity' => '8'])
            ->set('bulkReason', 'Forged row')->call('postBulkAdjustment')->assertStatus(422);
        $this->assertDatabaseCount('stock_movements', 3);
    }

    public function test_concurrent_draft_edits_are_rejected_without_overwriting_the_saved_count(): void
    {
        $variants = $this->variants();
        [$snapshot, $entries] = $this->payload($variants);
        app(BulkInventoryAdjustments::class)->save($this->actor, $snapshot, $entries, 'Count', null, false);
        $draft = InventoryAdjustment::firstOrFail();
        $page = $this->page()->mountAction('bulkAdjustment', ['batchUuid' => $draft->batch_uuid]);
        app(InventoryAdjustmentLifecycle::class)->update($this->actor, $draft, ['physical_quantity' => '9', 'reason' => 'Recount']);

        $page->set('bulkReason', 'Other recount')->call('saveBulkAdjustment')->assertHasErrors();

        $this->assertDatabaseHas('inventory_adjustment_drafts', ['id' => $draft->id, 'physical_quantity' => '9', 'reason' => 'Recount']);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_bulk_draft_preserves_overrides_exclusions_and_multiple_colors_when_reopened(): void
    {
        [$first, $second, $third] = $this->variants();
        $page = $this->page()->mountAction('bulkAdjustment')->assertHasNoErrors();
        $page->set('bulkEntries.'.$first->id.'.physical_quantity', '8')
            ->set('bulkEntries.'.$second->id.'.selected', false)
            ->set('bulkEntries.'.$third->id.'.physical_quantity', '12')
            ->set('bulkReason', 'All colors counted')->set('bulkNotes', 'Shelf review')->call('saveBulkAdjustment')->assertHasNoErrors();
        $batch = InventoryAdjustment::firstOrFail()->batch_uuid;
        $this->assertDatabaseCount('inventory_adjustment_drafts', 2);
        $this->assertDatabaseMissing('inventory_adjustment_drafts', ['variant_id' => $second->id]);
        $this->assertDatabaseHas('inventory_adjustment_drafts', ['variant_id' => $third->id, 'physical_quantity' => '12', 'notes' => 'Shelf review']);
        $this->page()->mountAction('bulkAdjustment', ['batchUuid' => $batch])
            ->assertSet('bulkEntries.'.$first->id.'.physical_quantity', '8')
            ->assertSet('bulkEntries.'.$second->id.'.selected', false)
            ->assertSet('bulkEntries.'.$third->id.'.physical_quantity', '12');
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_bulk_posts_all_sizes_atomically_and_duplicate_submission_has_no_extra_movements(): void
    {
        $variants = $this->variants();
        [$snapshot, $entries] = $this->payload($variants);
        $entries[$variants[2]->id]['physical_quantity'] = '10';
        $service = app(BulkInventoryAdjustments::class);
        $service->save($this->actor, $snapshot, $entries, 'Count', null, true);
        $service->save($this->actor, $snapshot, $entries, 'Count', null, true);

        $this->assertSame(3, InventoryAdjustment::where('status', 'posted')->count());
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('inventory_cost_entries', 2);
        $this->assertDatabaseHas('stock_balances', ['variant_id' => $variants[0]->id, 'quantity_on_hand' => '8', 'quantity_available' => '6']);
        $this->assertDatabaseHas('inventory_cost_states', ['variant_id' => $variants[1]->id, 'total_value' => '16']);
    }

    public function test_failed_later_line_rolls_back_earlier_stock_costing_and_drafts(): void
    {
        $variants = $this->variants();
        [$snapshot, $entries] = $this->payload($variants);
        InventoryCostState::where('variant_id', $variants[2]->id)->delete();

        $this->rejectInventory(fn () => app(BulkInventoryAdjustments::class)->save($this->actor, $snapshot, $entries, 'Count', null, true));

        $this->assertDatabaseCount('inventory_adjustment_drafts', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_cost_entries', 0);
        $this->assertSame('10.0000', $this->balance()->quantity_on_hand);
        $this->assertDatabaseHas('inventory_cost_states', ['variant_id' => $variants[0]->id, 'total_value' => '20']);
    }

    public function test_post_reads_fresh_balances_and_rejects_stock_changes_after_draft_save(): void
    {
        $variants = $this->variants();
        [$snapshot, $entries] = $this->payload($variants);
        $service = app(BulkInventoryAdjustments::class);
        $service->save($this->actor, $snapshot, $entries, 'Count', null, false);
        StockBalance::where('variant_id', $variants[2]->id)->update(['quantity_on_hand' => '11', 'quantity_available' => '9']);

        $this->rejectInventory(fn () => $service->save($this->actor, $snapshot, $entries, 'Count', null, true));

        $this->assertSame(3, InventoryAdjustment::where('status', 'draft')->count());
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame('10.0000', $this->balance()->quantity_on_hand);
    }

    public function test_reserved_quantity_failure_rolls_back_the_whole_batch(): void
    {
        $variants = $this->variants();
        [$snapshot, $entries] = $this->payload($variants);
        $entries[$variants[2]->id]['physical_quantity'] = '1';

        $this->rejectInventory(fn () => app(BulkInventoryAdjustments::class)->save($this->actor, $snapshot, $entries, 'Count', null, true));

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_adjustment_drafts', 0);
    }

    public function test_bulk_editor_distinguishes_missing_and_zero_balances_and_excludes_unallocated(): void
    {
        $this->stock($this->variant, '0', '0');
        $missing = ProductVariant::factory()->create(['product_id' => $this->variant->product_id]);
        $pool = ProductVariant::factory()->create(['product_id' => $this->variant->product_id, 'unallocated_product_id' => $this->variant->product_id]);
        $this->stock($pool);

        $page = $this->page()->mountAction('bulkAdjustment')->assertHasNoErrors();

        $this->assertArrayHasKey($this->variant->id, $page->get('bulkEntries'));
        $this->assertArrayNotHasKey($missing->id, $page->get('bulkEntries'));
        $this->assertArrayNotHasKey($pool->id, $page->get('bulkEntries'));
        $page->assertSee(__('inventory.bulk.unregistered'));
    }

    public function test_unauthorized_location_is_rejected_even_after_metadata_is_cached(): void
    {
        config(['read_cache.enabled' => true, 'read_cache.store' => 'array']);
        $this->page()->assertSuccessful();
        $foreign = Location::create(['name' => 'Other branch', 'type' => 'branch']);

        $this->page()->set('location', (string) $foreign->id)->assertForbidden();

        $this->assertDatabaseCount('inventory_adjustment_drafts', 0);
    }

    public function test_redis_metadata_hits_and_invalidates_after_committed_product_and_variant_updates(): void
    {
        config(['read_cache.enabled' => true, 'read_cache.store' => 'redis', 'read_cache.prefix' => 'inventory-page-test:'.Str::uuid()]);
        app()->forgetInstance(ReadModelCache::class);
        app('redis')->connection('cache')->ping();
        $service = app(ProductInventoryMetadata::class);
        $uuid = $this->variant->product->uuid;
        Event::fake([CacheHit::class, CacheMissed::class]);
        $service->product($uuid);
        Event::assertDispatched(CacheMissed::class);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service->product($uuid);
        Event::assertDispatched(CacheHit::class);
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();

        DB::transaction(fn () => $this->variant->product->update(['name' => 'Updated catalog name']));
        $this->assertSame('Updated catalog name', $service->product($uuid)->name);
        DB::transaction(fn () => $this->variant->update(['sale_price' => '12.5']));
        $this->assertSame('12.5000', $service->product($uuid)->variants->firstWhere('id', $this->variant->id)->sale_price);
        DB::beginTransaction();
        $this->variant->product->update(['name' => 'Rolled back']);
        DB::rollBack();
        $this->assertSame('Updated catalog name', $service->product($uuid)->name);
    }

    public function test_catalog_relations_invalidate_the_page_metadata_after_commit(): void
    {
        $category = Category::factory()->create();
        $brand = Brand::factory()->create();
        $color = Color::factory()->create();
        $size = Size::factory()->create();
        $product = $this->variant->product;
        $product->update(['brand_id' => $brand->id, 'category_id' => $category->id]);
        $this->variant->update(['color_id' => $color->id, 'size_id' => $size->id]);
        $image = ProductImage::factory()->create(['product_id' => $product->id, 'product_variant_id' => $this->variant->id]);
        config(['read_cache.enabled' => true, 'read_cache.store' => 'redis', 'read_cache.prefix' => 'inventory-page-test:'.Str::uuid()]);
        $service = app(ProductInventoryMetadata::class);
        $service->product($product->uuid);

        foreach ([$category, $brand, $color, $size] as $model) {
            DB::transaction(fn () => $model->update(['name' => 'Changed '.$model->getTable()]));
            $metadata = $service->product($product->uuid);
            $actual = match ($model::class) {
                Category::class => $metadata->category->name,
                Brand::class => $metadata->brand->name,
                Color::class => $metadata->variants->get($this->variant->id)->color->name,
                Size::class => $metadata->variants->get($this->variant->id)->size->name,
            };
            $this->assertSame('Changed '.$model->getTable(), $actual);
        }
        DB::transaction(fn () => $image->update(['alt_text' => 'New image label']));
        $this->assertSame('New image label', $service->product($product->uuid)->variants->get($this->variant->id)->images->first()->alt_text);
    }

    public function test_fifo_bulk_post_uses_acquisition_cost_and_creates_a_layer_for_each_size(): void
    {
        $variants = $this->variants();
        InventoryValuationSetting::query()->update(['costing_method' => 'fifo']);
        StockBalance::query()->update(['quantity_on_hand' => '0', 'quantity_reserved' => '0', 'quantity_available' => '0']);
        InventoryCostState::query()->update(['on_hand_qty' => '0', 'total_value' => '0', 'avg_cost' => '0']);
        [$snapshot, $entries] = $this->payload($variants);
        foreach ($variants as $variant) {
            $snapshot['lines'][$variant->id]['observed_on_hand'] = '0';
            $snapshot['lines'][$variant->id]['observed_reserved'] = '0';
            $entries[$variant->id]['acquisition_unit_cost'] = '2';
        }

        app(BulkInventoryAdjustments::class)->save($this->actor, $snapshot, $entries, 'Opening count', null, true);

        $this->assertDatabaseCount('fifo_layers', 3);
        foreach ($variants as $variant) {
            $this->assertDatabaseHas('fifo_layers', ['variant_id' => $variant->id, 'remaining_qty' => '8', 'unit_cost' => '2']);
        }
    }

    public function test_standard_bulk_post_preserves_current_standard_cost(): void
    {
        $variants = $this->variants();
        InventoryValuationSetting::query()->update(['costing_method' => 'standard']);
        foreach ($variants as $variant) {
            $standard = InventoryStandardCost::factory()->create(['variant_id' => $variant->id, 'standard_cost' => '2']);
            InventoryStandardCostRevision::factory()->create(['standard_cost_id' => $standard->id, 'new_cost' => '2', 'effective_at' => now()->subMinute()]);
        }
        [$snapshot, $entries] = $this->payload($variants);

        app(BulkInventoryAdjustments::class)->save($this->actor, $snapshot, $entries, 'Count', null, true);

        $this->assertDatabaseCount('inventory_cost_entries', 3);
        $this->assertSame(3, InventoryCostEntry::where('method', 'standard')->where('unit_cost', '2')->where('total_cost', '-4')->count());
    }

    private function page(): Testable
    {
        return Livewire::withQueryParams(['location' => (string) $this->location->id, 'variant' => (string) $this->variant->id])
            ->test(ProductInventory::class, ['productUuid' => $this->variant->product->uuid]);
    }

    /** @return array<int, ProductVariant> */
    private function variants(): array
    {
        $this->variant->product->update(['category_id' => Category::factory()->create()->id]);
        $color = Color::factory()->create();
        $this->variant->update(['color_id' => $color->id, 'size_id' => Size::factory()->create()->id]);
        $second = ProductVariant::factory()->create(['product_id' => $this->variant->product_id, 'color_id' => $color->id, 'size_id' => Size::factory()->create()->id]);
        $third = ProductVariant::factory()->create(['product_id' => $this->variant->product_id, 'color_id' => Color::factory()->create()->id, 'size_id' => $this->variant->size_id]);
        InventoryValuationSetting::create(['category_id' => $this->variant->product->category_id, 'costing_method' => 'avco']);
        foreach ([$this->variant, $second, $third] as $variant) {
            $this->stock($variant);
            InventoryCostState::create(['variant_id' => $variant->id, 'location_id' => $this->location->id, 'on_hand_qty' => '10', 'total_value' => '20', 'avg_cost' => '2']);
        }

        return [$this->variant, $second, $third];
    }

    private function stock(ProductVariant $variant, string $quantity = '10', string $reserved = '2'): void
    {
        StockBalance::create(['variant_id' => $variant->id, 'location_id' => $this->location->id, 'quantity_on_hand' => $quantity,
            'quantity_reserved' => $reserved, 'quantity_available' => (string) ((int) $quantity - (int) $reserved)]);
    }

    /** @param array<int, ProductVariant> $variants
     * @return array{array<string, mixed>, array<int, array<string, mixed>>}
     */
    private function payload(array $variants): array
    {
        $snapshot = ['uuid' => (string) Str::uuid7(), 'product_id' => $this->variant->product_id, 'location_id' => $this->location->id, 'lines' => []];
        $entries = [];
        foreach ($variants as $variant) {
            $snapshot['lines'][$variant->id] = ['uuid' => (string) Str::uuid7(), 'observed_on_hand' => '10', 'observed_reserved' => '2', 'payload_hash' => null];
            $entries[$variant->id] = ['selected' => true, 'physical_quantity' => '8', 'acquisition_unit_cost' => null];
        }

        return [$snapshot, $entries];
    }
}
