<?php

namespace Tests\Feature;

use App\Modules\Inventory\Filament\Pages\ProductInventory;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Products\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\InventoryTestSetup;
use Tests\Concerns\UsesIsolatedDatabase;
use Tests\TestCase;

class ProductInventoryPerformanceTest extends TestCase
{
    use InventoryTestSetup;
    use UsesIsolatedDatabase;

    public function test_product_page_response_measurements(): void
    {
        $this->setUpInventory();
        $this->withoutVite();
        config(['read_cache.enabled' => true, 'read_cache.store' => 'redis']);
        $variants = ProductVariant::factory()->count(11)->create(['product_id' => $this->variant->product_id]);
        foreach ($variants->push($this->variant) as $variant) {
            StockBalance::create(['variant_id' => $variant->id, 'location_id' => $this->location->id,
                'quantity_on_hand' => '10', 'quantity_reserved' => '2', 'quantity_available' => '8']);
        }
        foreach (['cold', 'warm'] as $temperature) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $start = hrtime(true);
            $page = Livewire::withQueryParams(['location' => (string) $this->location->id, 'variant' => (string) $this->variant->id])
                ->test(ProductInventory::class, ['productUuid' => $this->variant->product->uuid])->assertSuccessful();
            $this->report($temperature.' initial', $start);
            DB::flushQueryLog();
            $start = hrtime(true);
            $page->set('metric', 'on_hand')->assertSuccessful();
            $this->report($temperature.' livewire', $start);
            DB::disableQueryLog();
        }
    }

    private function report(string $label, int $start): void
    {
        $elapsed = (hrtime(true) - $start) / 1e6;
        $queries = DB::getQueryLog();
        $unique = array_unique(array_map(fn (array $query): string => $query['query'].json_encode($query['bindings']), $queries));
        fwrite(STDOUT, "\n".json_encode(['sample' => $label, 'queries' => count($queries), 'duplicates' => count($queries) - count($unique),
            'sql_ms' => round(array_sum(array_column($queries, 'time')), 2), 'response_ms' => round($elapsed, 2)])."\n");
    }
}
