<?php

namespace Tests\Feature;

use App\Modules\AccessManagement\Database\Seeders\AccessManagementSeeder;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\Inventory\Filament\Resources\SizeAllocations\Pages\CreateSizeAllocation;
use App\Modules\Inventory\Filament\Resources\SizeAllocations\SizeAllocationResource;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Services\SizeAllocationPresentation;
use App\Modules\Inventory\Services\SizeAllocationService;
use App\Modules\InventoryCosting\Models\InventoryCostState;
use App\Modules\InventoryCosting\Models\InventoryValuationSetting;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\UnallocatedVariantService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\TestCase;

class SizeAllocationLimitTest extends TestCase
{
    use UsesIsolatedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccessManagementSeeder::class);
        Module::whereIn('code', ['products', 'inventory'])->update(['is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $actor = $this->provisionTestSuperAdmin();
        $actor->forceFill(['must_change_password' => false])->save();
        $this->actingAs($actor);
    }

    public function test_one_hundred_combinations_render_and_save_through_filament(): void
    {
        $actor = auth()->user();
        $location = Location::create(['name' => 'Isolated allocation warehouse', 'type' => 'warehouse', 'is_active' => true]);
        $product = Product::factory()->create();
        $source = app(UnallocatedVariantService::class)->ensure($actor, $product);
        StockBalance::create(['variant_id' => $source->id, 'location_id' => $location->id, 'quantity_on_hand' => '2000', 'quantity_available' => '2000']);
        $colors = Color::factory()->count(10)->sequence(fn ($sequence): array => ['name' => 'Grid color '.$sequence->index])->create()->modelKeys();
        $sizes = Size::factory()->count(10)->create()->modelKeys();
        $items = app(SizeAllocationPresentation::class)->grid($actor, $product->id, $colors, $sizes);
        $this->assertCount(100, $items);
        $items = array_map(fn (array $item): array => array_replace($item, ['quantity' => '1']), $items);
        Livewire::test(CreateSizeAllocation::class)->fillForm([
            'brand_id' => $product->brand_id ?? 'none', 'product_id' => $product->id, 'location_id' => $location->id,
            'allocation_colors' => $colors, 'allocation_sizes' => $sizes, 'items' => $items,
        ])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseCount('inventory_size_allocation_items', 100);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame(101, $product->variants()->count());
    }

    /** @return array{product: Product, location: Location, colors: list<int>, sizes: list<int>, items: array<string, array<string, mixed>>} */
    private function grid(int $sizeCount, int $colorCount = 1): array
    {
        $location = Location::create(['name' => 'Limit test warehouse', 'type' => 'warehouse', 'is_active' => true]);
        $product = Product::factory()->create();
        $source = app(UnallocatedVariantService::class)->ensure(auth()->user(), $product);
        StockBalance::create(['variant_id' => $source->id, 'location_id' => $location->id, 'quantity_on_hand' => '2000', 'quantity_available' => '2000']);
        $colors = Color::factory()->count($colorCount)->sequence(fn ($sequence): array => ['name' => 'Boundary color '.$sequence->index])->create()->modelKeys();
        $sizes = Size::factory()->count($sizeCount)->create()->modelKeys();
        $items = app(SizeAllocationPresentation::class)->grid(auth()->user(), $product->id, $colors, $sizes);

        return compact('product', 'location', 'colors', 'sizes', 'items');
    }

    public function test_99_and_the_configured_500_combinations_generate_without_truncation(): void
    {
        $this->assertSame(200, SizeAllocationService::maxCombinations());
        config(['inventory.size_allocation_max_combinations' => 500]);
        $fixture = $this->grid(500);
        $this->assertCount(500, $fixture['items']);
        $this->assertCount(99, app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id, $fixture['colors'], array_slice($fixture['sizes'], 0, 99)));
        $this->assertCount(100, app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id, $fixture['colors'], array_slice($fixture['sizes'], 0, 100)));
        $extraSize = Size::factory()->create();
        $this->assertSame($fixture['items'], app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id, $fixture['colors'], [...$fixture['sizes'], $extraSize->id], $fixture['items']));
        try {
            app(SizeAllocationService::class)->create(auth()->user(), [
                'product_id' => $fixture['product']->id, 'location_id' => $fixture['location']->id,
                'items' => [...array_values($fixture['items']), ['size_id' => $extraSize->id, 'color_id' => $fixture['colors'][0], 'quantity' => '1']],
            ], (string) Str::uuid7());
            $this->fail('501 rows were accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }
        $this->assertDatabaseCount('inventory_size_allocations', 0);
        $this->assertSame(1, $fixture['product']->variants()->count());
    }

    public function test_normalized_duplicate_selections_preserve_quantities_and_existing_variant_identities(): void
    {
        $fixture = $this->grid(2, 2);
        $variant = ProductVariant::factory()->create(['product_id' => $fixture['product']->id, 'size_id' => $fixture['sizes'][0], 'color_id' => $fixture['colors'][0]]);
        $items = app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id, $fixture['colors'], $fixture['sizes']);
        $items['variant-'.$variant->id]['quantity'] = '7';
        $colors = [$fixture['colors'][0], (string) $fixture['colors'][0], $fixture['colors'][1]];
        $sizes = [$fixture['sizes'][0], '0'.$fixture['sizes'][0], $fixture['sizes'][1]];
        $grid = app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id, $colors, $sizes, $items);
        $this->assertCount(4, $grid);
        $this->assertSame('7', $grid['variant-'.$variant->id]['quantity']);
        $this->assertSame($variant->id, $grid['variant-'.$variant->id]['variant_id']);
        $this->assertSame(4, SizeAllocationPresentation::combinationCount($colors, $sizes));
        $this->assertSame([null, $fixture['colors'][0]], SizeAllocationPresentation::selectionIds(['none', null, $fixture['colors'][0], (string) $fixture['colors'][0]], true));
        $this->assertNull(SizeAllocationPresentation::selectionIds([0]));
        $this->assertNull(SizeAllocationPresentation::selectionIds([false], true));
        $this->assertNull(SizeAllocationPresentation::selectionIds([str_repeat('9', 25)]));
    }

    public function test_one_above_a_configured_limit_preserves_rows_and_cannot_save_or_post(): void
    {
        $fixture = $this->grid(3);
        $items = array_map(fn (array $item): array => array_replace($item, ['quantity' => '1']), $fixture['items']);
        $service = app(SizeAllocationService::class);
        $data = ['product_id' => $fixture['product']->id, 'location_id' => $fixture['location']->id, 'items' => $items];
        $draft = $service->create(auth()->user(), $data, (string) Str::uuid7());
        config(['inventory.size_allocation_max_combinations' => 2]);
        $this->assertSame($items, app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id, $fixture['colors'], $fixture['sizes'], $items));
        foreach (['create', 'update', 'post'] as $operation) {
            try {
                match ($operation) {
                    'create' => $service->create(auth()->user(), $data, (string) Str::uuid7()),
                    'update' => $service->update(auth()->user(), $draft, $data, $service->revision($draft)),
                    'post' => $service->post(auth()->user(), $draft, $service->revision($draft)),
                };
                $this->fail('Over-limit '.$operation.' was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('items', $exception->errors());
            }
        }
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertDatabaseCount('inventory_size_allocations', 1);
        $this->assertDatabaseCount('inventory_size_allocation_items', 3);
        $this->assertSame(4, $fixture['product']->variants()->count());
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_cost_entries', 0);
    }

    public function test_selection_overflow_keeps_entered_quantities_until_selections_are_valid_again(): void
    {
        config(['inventory.size_allocation_max_combinations' => 2]);
        $fixture = $this->grid(2);
        $extraSize = Size::factory()->create();
        $items = array_map(fn (array $item): array => array_replace($item, ['quantity' => '3']), $fixture['items']);
        $page = Livewire::test(CreateSizeAllocation::class)->fillForm([
            'brand_id' => $fixture['product']->brand_id ?? 'none', 'product_id' => $fixture['product']->id, 'location_id' => $fixture['location']->id,
            'allocation_colors' => $fixture['colors'], 'allocation_sizes' => $fixture['sizes'], 'items' => $items,
        ]);
        $before = $page->get('data.items');
        $page->set('data.allocation_sizes', [...$fixture['sizes'], $extraSize->id]);
        $this->assertSame($before, $page->get('data.items'));
        $page->call('create')->assertHasFormErrors(['items']);
        $page->set('data.allocation_sizes', $fixture['sizes']);
        $this->assertSame(array_column($before, 'quantity'), array_column($page->get('data.items'), 'quantity'));
    }

    public function test_automatic_existing_variant_queries_reject_overflow_instead_of_truncating(): void
    {
        $fixture = $this->grid(3);
        foreach ($fixture['items'] as $item) {
            ProductVariant::factory()->create(['product_id' => $fixture['product']->id, 'size_id' => $item['size_id'], 'color_id' => $item['color_id']]);
        }
        config(['inventory.size_allocation_max_combinations' => 2]);
        $this->expectException(ValidationException::class);
        app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id);
    }

    public function test_two_hundred_combination_limit_accepts_a_mixed_draft_and_rejects_201_rows(): void
    {
        $this->assertSame(200, SizeAllocationService::maxCombinations());
        $fixture = $this->grid(10, 20);
        $this->assertCount(200, $fixture['items']);
        $rows = [];
        foreach (array_slice($fixture['items'], 0, 199) as $item) {
            $rows[] = ProductVariant::factory()->make(['product_id' => $fixture['product']->id, 'size_id' => $item['size_id'], 'color_id' => $item['color_id']])
                ->forceFill(['uuid' => (string) Str::uuid7(), 'created_at' => now(), 'updated_at' => now()])->getAttributes();
        }
        ProductVariant::insert($rows);
        $items = app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id, $fixture['colors'], $fixture['sizes']);
        $this->assertCount(199, array_filter(array_column($items, 'variant_id')));
        $items = array_map(fn (array $item): array => array_replace($item, ['quantity' => '1']), $items);
        $data = ['product_id' => $fixture['product']->id, 'location_id' => $fixture['location']->id, 'items' => $items];
        Livewire::test(CreateSizeAllocation::class)->assertFormFieldExists('items', fn ($field): bool => $field->getMaxItems() === 200);
        $service = app(SizeAllocationService::class);
        $draft = $service->create(auth()->user(), $data, (string) Str::uuid7());
        $this->assertCount(200, $draft->items);
        $this->assertSame(201, $fixture['product']->variants()->count());
        $updated = $service->update(auth()->user(), $draft, [...$data, 'notes' => 'Updated 200-combination draft'], $service->revision($draft));
        $this->assertCount(200, $updated->items);
        $this->assertSame('Updated 200-combination draft', $updated->notes);
        $this->assertCount(200, app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id));
        try {
            $service->create(auth()->user(), [...$data, 'items' => [...array_values($items), array_values($items)[0]]], (string) Str::uuid7());
            $this->fail('201 allocation rows were accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
            $this->assertStringContainsString('200', implode(' ', $exception->errors()['items']));
        }
        $this->assertDatabaseCount('inventory_size_allocations', 1);
        $this->assertDatabaseCount('inventory_size_allocation_items', 200);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseCount('inventory_cost_entries', 0);
        $this->assertSame(201, $fixture['product']->variants()->count());
    }

    public function test_large_grid_render_update_draft_and_edit_performance(): void
    {
        if (getenv('ALLOCATION_CAPTURE_PERFORMANCE') !== '1') {
            $this->markTestSkipped('Set ALLOCATION_CAPTURE_PERFORMANCE=1 to run the allocation benchmark.');
        }
        config(['inventory.size_allocation_max_combinations' => 500]);
        $fixture = $this->grid(25, 20);
        $this->assertCount(500, $fixture['items']);
        $rows = [];
        foreach ($fixture['items'] as $item) {
            $rows[] = ProductVariant::factory()->make(['product_id' => $fixture['product']->id, 'size_id' => $item['size_id'], 'color_id' => $item['color_id']])
                ->forceFill(['uuid' => (string) Str::uuid7(), 'created_at' => now(), 'updated_at' => now()])->getAttributes();
        }
        ProductVariant::insert(array_slice($rows, 0, 100));
        $items = app(SizeAllocationPresentation::class)->grid(auth()->user(), $fixture['product']->id, $fixture['colors'], $fixture['sizes']);
        $items = array_map(fn (array $item): array => array_replace($item, ['quantity' => '1']), $items);
        $measurements = [];
        $measure = function (string $name, callable $operation) use (&$measurements): mixed {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $start = hrtime(true);
            try {
                return $operation();
            } finally {
                $measurements[$name] = ['milliseconds' => round((hrtime(true) - $start) / 1e6, 2), 'queries' => count(DB::getQueryLog()), 'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2)];
                DB::disableQueryLog();
                DB::flushQueryLog();
                if (getenv('ALLOCATION_CAPTURE_PERFORMANCE') === '1') {
                    file_put_contents(storage_path('framework/testing/allocation-500-performance.json'), json_encode($measurements, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
                }
            }
        };
        $state = ['brand_id' => $fixture['product']->brand_id ?? 'none', 'product_id' => $fixture['product']->id, 'location_id' => $fixture['location']->id,
            'allocation_colors' => $fixture['colors'], 'allocation_sizes' => $fixture['sizes'], 'items' => $items];
        $measure('render_100', fn () => $this->get(SizeAllocationResource::getUrl('create', ['product' => $fixture['product']->id, 'location' => $fixture['location']->id]))->assertOk());
        ProductVariant::insert(array_slice($rows, 100));
        $response = $measure('render_500', fn () => $this->get(SizeAllocationResource::getUrl('create', ['product' => $fixture['product']->id, 'location' => $fixture['location']->id]))->assertOk());
        $this->assertLessThan(150, $measurements['render_500']['queries']);
        $html = $response->getContent();
        preg_match_all('/wire:snapshot="([^"]*)"/', $html, $matches);
        $snapshot = null;
        foreach ($matches[1] as $encoded) {
            $candidate = json_decode(html_entity_decode($encoded, ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
            if (isset($candidate['data']['submissionId'], $candidate['data']['data'])) {
                $snapshot = $candidate;
                break;
            }
        }
        $this->assertNotNull($snapshot);
        $firstKey = array_key_first($items);
        $measure('quantity_update_500', fn () => $this->withHeader('X-Livewire', 'true')->postJson(app('livewire')->getUpdateUri(), [
            'components' => [['snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'calls' => [], 'updates' => ['data.items.'.$firstKey.'.quantity' => '2']]],
        ])->assertOk());
        $this->assertLessThan(150, $measurements['quantity_update_500']['queries']);
        $service = app(SizeAllocationService::class);
        $draft = $measure('save_500', fn () => $service->create(auth()->user(), $state, (string) Str::uuid7()));
        $this->assertCount(500, $draft->items);
        $draft = $measure('update_draft_500', fn () => $service->update(auth()->user(), $draft, $state, $service->revision($draft)));
        $this->flushHeaders();
        $measure('edit_500', fn () => $this->get(SizeAllocationResource::getUrl('edit', ['record' => $draft]))->assertOk());
        $this->assertLessThan(150, $measurements['edit_500']['queries']);
        $this->assertSame(501, $fixture['product']->variants()->count());
        $this->assertDatabaseCount('stock_movements', 0);
        Module::where('code', 'inventory_costing')->update(['is_active' => true]);
        $fixture['product']->update(['category_id' => Category::factory()->create()->id]);
        InventoryValuationSetting::create(['category_id' => $fixture['product']->category_id, 'costing_method' => 'avco']);
        $source = $fixture['product']->variants()->whereNotNull('unallocated_product_id')->firstOrFail();
        InventoryCostState::create(['variant_id' => $source->id, 'location_id' => $fixture['location']->id,
            'on_hand_qty' => '2000', 'total_value' => '4000', 'avg_cost' => '2']);
        $posted = $measure('post_500', fn () => $service->post(auth()->user(), $draft, $service->revision($draft)));
        $this->assertSame('posted', $posted->status);
        $this->assertSame('2000.0000', (string) StockBalance::sum('quantity_on_hand'));
        $this->assertSame('4000.0000', (string) InventoryCostState::sum('total_value'));
        $this->assertDatabaseCount('stock_movements', 1000);
        if (getenv('ALLOCATION_CAPTURE_PERFORMANCE') === '1') {
            file_put_contents(storage_path('framework/testing/allocation-500-performance.json'), json_encode($measurements, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            file_put_contents(storage_path('framework/testing/allocation-500.html'), $html);
        }
    }
}
