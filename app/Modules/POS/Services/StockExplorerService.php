<?php

namespace App\Modules\POS\Services;

use App\Filament\ReadModelCache;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\User;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use App\Modules\Products\Services\CommercialMedia;
use App\Modules\Products\Services\SellingPriceResolver;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class StockExplorerService
{
    private const PER_PAGE = 12;

    /** @return list<array{id: int, name: string, code: ?string, type: string, is_current: bool}> */
    public function locations(User $actor, int $currentLocationId): array
    {
        $this->authorizeView($actor, $currentLocationId);
        $ids = [(int) $currentLocationId];

        if (app(PosAccess::class)->can($actor, PosPermissions::STOCK_EXPLORER_ALL_LOCATIONS_VIEW)) {
            $ids = Location::query()->where('is_active', true)->whereIn('type', ['branch', 'warehouse'])->pluck('id')->map(fn ($id): int => (int) $id)->all();
        } elseif (app(PosAccess::class)->can($actor, PosPermissions::STOCK_EXPLORER_CROSS_LOCATION_VIEW)) {
            $ids = array_values(array_unique([...$ids, ...$actor->locations()->where('is_active', true)->whereIn('type', ['branch', 'warehouse'])->pluck('locations.id')->map(fn ($id): int => (int) $id)->all()]));
        }

        sort($ids);

        return Location::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->whereIn('type', ['branch', 'warehouse'])
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$currentLocationId])
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'type'])
            ->map(fn (Location $location): array => [
                'id' => (int) $location->id,
                'name' => $location->name,
                'code' => $location->code,
                'type' => $location->type,
                'is_current' => (int) $location->id === $currentLocationId,
            ])
            ->all();
    }

    /** @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int, page: int, last_page: int}
     */
    public function search(User $actor, int $currentLocationId, array $filters, int $page): array
    {
        $locations = $this->locations($actor, $currentLocationId);
        $locationIds = array_column($locations, 'id');
        $filters = Validator::make($filters, [
            'name' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
            'sku' => ['nullable', 'string', 'max:120'],
            'barcode' => ['nullable', 'string', 'max:120'],
            'brand_id' => ['nullable', 'integer', 'min:1'],
            'category_id' => ['nullable', 'integer', 'min:1'],
            'size_id' => ['nullable', 'integer', 'min:1'],
            'color_id' => ['nullable', 'integer', 'min:1'],
            'location_id' => ['nullable', 'integer', 'min:1'],
            'available_only' => ['nullable', 'boolean'],
            'out_of_stock' => ['nullable', 'boolean'],
        ], [], [
            'name' => __('pos.stock_explorer.filters.name'),
            'sku' => __('pos.stock_explorer.filters.sku'),
            'barcode' => __('pos.stock_explorer.filters.barcode'),
        ])->validate();
        $filters = array_replace([
            'name' => '', 'q' => '', 'sku' => '', 'barcode' => '', 'brand_id' => null, 'category_id' => null,
            'size_id' => null, 'color_id' => null, 'location_id' => null,
            'available_only' => false, 'out_of_stock' => false,
        ], $filters);

        $selectedLocationId = $filters['location_id'] !== null ? (int) $filters['location_id'] : null;
        if ($selectedLocationId !== null && ! in_array($selectedLocationId, $locationIds, true)) {
            abort(403);
        }
        $aggregateLocationIds = $selectedLocationId === null ? $locationIds : [$selectedLocationId];

        $variantScope = function (Builder $variants) use ($filters): void {
            $variants->where('product_variants.is_active', true)
                ->whereNull('product_variants.unallocated_product_id')
                ->when($filters['size_id'] !== null, fn (Builder $query) => $query->where('product_variants.size_id', (int) $filters['size_id']))
                ->when($filters['color_id'] !== null, fn (Builder $query) => $query->where('product_variants.color_id', (int) $filters['color_id']))
                ->when($filters['sku'] !== '', fn (Builder $query) => $query->where('product_variants.sku', 'like', '%'.trim((string) $filters['sku']).'%'))
                ->when($filters['barcode'] !== '', fn (Builder $query) => $query->where('product_variants.barcode', 'like', '%'.trim((string) $filters['barcode']).'%'));
        };

        $query = Product::query()
            ->where('products.is_active', true)
            ->where('products.status', 'active')
            ->when($filters['brand_id'] !== null, fn (Builder $query) => $query->where('products.brand_id', (int) $filters['brand_id']))
            ->when($filters['category_id'] !== null, fn (Builder $query) => $query->where('products.category_id', (int) $filters['category_id']))
            ->when(trim((string) $filters['name']) !== '', fn (Builder $query) => $query->where('products.name', 'like', '%'.trim((string) $filters['name']).'%'))
            ->when(trim((string) $filters['q']) !== '', function (Builder $query) use ($filters, $variantScope): void {
                $term = trim((string) $filters['q']);
                $query->where(function (Builder $search) use ($term, $variantScope): void {
                    $search->where('products.name', 'like', '%'.$term.'%')
                        ->orWhere('products.default_sku', 'like', '%'.$term.'%')
                        ->orWhereHas('variants', function (Builder $variants) use ($term, $variantScope): void {
                            $variantScope($variants);
                            $variants->where(function (Builder $variantSearch) use ($term): void {
                                $variantSearch->where('product_variants.sku', 'like', '%'.$term.'%')
                                    ->orWhere('product_variants.barcode', 'like', '%'.$term.'%');
                            });
                        });
                });
            })
            ->whereHas('variants', $variantScope);

        if ($filters['available_only']) {
            $query->whereHas('variants', function (Builder $variants) use ($variantScope, $aggregateLocationIds): void {
                $variantScope($variants);
                $variants->whereHas('stockBalances', fn (Builder $balances) => $balances
                    ->whereIn('location_id', $aggregateLocationIds)
                    ->where('quantity_available', '>', 0));
            });
        }
        if ($filters['out_of_stock']) {
            $query->whereDoesntHave('variants', function (Builder $variants) use ($variantScope, $aggregateLocationIds): void {
                $variantScope($variants);
                $variants->whereHas('stockBalances', fn (Builder $balances) => $balances
                    ->whereIn('location_id', $aggregateLocationIds)
                    ->where('quantity_available', '>', 0));
            });
        }

        $paginator = $query
            ->with([
                'brand:id,name',
                'category:id,name',
                'images' => fn ($query) => $query->whereNull('product_variant_id')->where('disk', 'public')->orderByDesc('is_primary')->orderBy('sort_order')->limit(1),
                'variants' => fn ($variants) => $variants
                    ->select(['id', 'product_id', 'size_id', 'color_id', 'sku', 'barcode', 'sale_price', 'has_custom_sale_price', 'is_active', 'unallocated_product_id'])
                    ->where('is_active', true)
                    ->whereNull('unallocated_product_id')
                    ->with(['size:id,name', 'color:id,name'])
                    ->with(['images' => fn ($images) => $images->where('disk', 'public')->orderByDesc('is_primary')->orderBy('sort_order')->limit(1)]),
            ])
            ->orderBy('name')
            ->paginate(self::PER_PAGE, ['id', 'brand_id', 'category_id', 'name', 'default_sku', 'has_fixed_selling_price', 'sale_price'], 'page', max(1, $page));

        $productIds = $paginator->getCollection()->pluck('id')->all();
        $variantIds = $paginator->getCollection()->flatMap(fn (Product $product): array => $product->variants->pluck('id')->all())->unique()->values()->all();

        $stocks = DB::table('stock_balances')
            ->join('product_variants', 'product_variants.id', '=', 'stock_balances.variant_id')
            ->whereIn('stock_balances.location_id', $aggregateLocationIds)
            ->whereIn('stock_balances.variant_id', $variantIds)
            ->where('product_variants.is_active', true)
            ->whereNull('product_variants.unallocated_product_id')
            ->groupBy('product_variants.product_id', 'stock_balances.location_id')
            ->selectRaw('product_variants.product_id, stock_balances.location_id, COALESCE(SUM(stock_balances.quantity_available), 0) as available')
            ->get()
            ->groupBy('product_id');

        $items = $paginator->getCollection()->map(function (Product $product) use ($stocks, $currentLocationId): array {
            $rows = $stocks->get((int) $product->id, collect());
            $byLocation = $rows->keyBy('location_id');
            $currentAvailable = (string) ($byLocation->get((string) $currentLocationId)->available
                ?? $byLocation->get($currentLocationId)->available ?? '0');
            $crossAvailable = $rows->sum(fn ($row): float => (float) $row->available);
            $locationCount = $rows->filter(fn ($row): bool => (float) $row->available > 0)->count();
            $variants = $product->variants->map(function (ProductVariant $variant) use ($product): array {
                $variant->setRelation('product', $product);

                return [
                    'id' => (int) $variant->id,
                    'color_id' => $variant->color_id === null ? null : (int) $variant->color_id,
                    'sku' => $variant->sku,
                    'barcode' => $variant->barcode,
                    'size' => $variant->size?->name,
                    'color' => $variant->color?->name,
                    'color_hex' => $variant->color?->hex_code,
                    'price' => app(SellingPriceResolver::class)->resolve($variant),
                    'image' => app(CommercialMedia::class)->variantUrl($variant),
                ];
            })->all();

            $prices = array_map(fn (array $variant): string => $variant['price'], $variants);
            $minPrice = $prices === [] ? '0.0000' : (string) BigDecimal::of(min($prices))->toScale(4);
            $maxPrice = $prices === [] ? '0.0000' : (string) BigDecimal::of(max($prices))->toScale(4);

            return [
                'id' => (int) $product->id,
                'name' => $product->name,
                'brand' => $product->brand?->name,
                'category' => $product->category?->name,
                'sku' => $product->default_sku,
                'image' => app(CommercialMedia::class)->publicUrl($product->images->first()?->path, 'products/'),
                'price_min' => $minPrice,
                'price_max' => $maxPrice,
                'available_current' => (string) BigDecimal::of($currentAvailable)->toScale(4),
                'available_all' => (string) BigDecimal::of((string) $crossAvailable)->toScale(4),
                'location_count' => $locationCount,
                'variants' => $variants,
            ];
        })->all();

        return [
            'items' => $items,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ];
    }

    /** @return array<string, mixed> */
    public function details(User $actor, int $currentLocationId, int $productId): array
    {
        $locations = $this->locations($actor, $currentLocationId);
        $locationIds = array_column($locations, 'id');
        $product = Product::query()
            ->whereKey($productId)
            ->where('is_active', true)
            ->where('status', 'active')
            ->with([
                'brand:id,name',
                'category:id,name',
                'images' => fn ($query) => $query->whereNull('product_variant_id')->where('disk', 'public')->orderByDesc('is_primary')->orderBy('sort_order'),
            ])
            ->firstOrFail(['id', 'brand_id', 'category_id', 'name', 'default_sku', 'has_fixed_selling_price', 'sale_price']);

        $variants = ProductVariant::query()
            ->where('product_id', $product->id)
            ->where('is_active', true)
            ->with([
                'size:id,name',
                'color:id,name',
                'images' => fn ($query) => $query->where('disk', 'public')->orderByDesc('is_primary')->orderBy('sort_order')->limit(1),
                'stockBalances' => fn ($query) => $query
                    ->select(['id', 'variant_id', 'location_id', 'quantity_available', 'quantity_on_hand', 'quantity_reserved'])
                    ->whereIn('location_id', $locationIds),
            ])
            ->orderBy('id')
            ->get(['id', 'uuid', 'product_id', 'size_id', 'color_id', 'sku', 'barcode', 'sale_price', 'has_custom_sale_price', 'is_active', 'unallocated_product_id']);

        $thresholds = DB::table('inventory_stock_policies')
            ->whereIn('variant_id', $variants->pluck('id')->all())
            ->whereIn('location_id', $locationIds)
            ->get(['variant_id', 'location_id', 'reorder_threshold'])
            ->mapWithKeys(fn ($row): array => [(int) $row->variant_id.':'.(int) $row->location_id => $row->reorder_threshold])
            ->all();

        $matrix = $variants->filter(fn (ProductVariant $variant): bool => ! $variant->isUnallocated())->map(function (ProductVariant $variant) use ($product, $locations, $thresholds): array {
            $variant->setRelation('product', $product);
            $balances = $variant->stockBalances->keyBy('location_id');
            $cells = [];
            $perLocation = [];
            $variantTotalAvailable = BigDecimal::zero();
            foreach ($locations as $location) {
                $balance = $balances->get($location['id']);
                $available = (string) ($balance?->quantity_available ?? '0.0000');
                $onHand = (string) ($balance?->quantity_on_hand ?? '0.0000');
                $reserved = (string) ($balance?->quantity_reserved ?? '0.0000');
                $availableDecimal = BigDecimal::of($available);
                $variantTotalAvailable = $variantTotalAvailable->plus($availableDecimal);
                $threshold = $thresholds[(int) $variant->id.':'.(int) $location['id']] ?? null;
                $status = $availableDecimal->isZero()
                    ? 'out'
                    : ($threshold !== null && $availableDecimal->isLessThanOrEqualTo(BigDecimal::of((string) $threshold)) ? 'low' : 'available');
                $cells[(int) $location['id']] = [
                    'on_hand' => (string) BigDecimal::of($onHand)->toScale(4),
                    'reserved' => (string) BigDecimal::of($reserved)->toScale(4),
                    'available' => (string) $availableDecimal->toScale(4),
                    'status' => $status,
                ];
                $perLocation[(int) $location['id']] = $availableDecimal;
            }

            return [
                'id' => (int) $variant->id,
                'color_id' => $variant->color_id === null ? null : (int) $variant->color_id,
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'size' => $variant->size?->name,
                'color' => $variant->color?->name,
                'color_hex' => $variant->color?->hex_code,
                'image' => app(CommercialMedia::class)->variantUrl($variant),
                'price' => app(SellingPriceResolver::class)->resolve($variant),
                'cells' => $cells,
                'total_available' => (string) $variantTotalAvailable->toScale(4),
            ];
        })->values()->all();

        $unknown = $variants->filter(fn (ProductVariant $variant): bool => $variant->isUnallocated())->map(function (ProductVariant $variant) use ($locations): array {
            $balances = $variant->stockBalances->keyBy('location_id');
            $total = BigDecimal::zero();
            $byLocation = [];
            foreach ($locations as $location) {
                $available = (string) ($balances->get($location['id'])?->quantity_available ?? '0.0000');
                $total = $total->plus(BigDecimal::of($available));
                $byLocation[(int) $location['id']] = (string) BigDecimal::of($available)->toScale(4);
            }

            return [
                'id' => (int) $variant->id,
                'label' => __('pos.stock_explorer.unknown_size'),
                'total_available' => (string) $total->toScale(4),
                'by_location' => $byLocation,
            ];
        })->values()->all();

        $locationTotals = [];
        foreach ($locations as $location) {
            $total = BigDecimal::zero();
            foreach ($matrix as $row) {
                $total = $total->plus(BigDecimal::of($row['cells'][$location['id']]['available']));
            }
            $locationTotals[$location['id']] = (string) $total->toScale(4);
        }

        $totalAvailable = array_reduce($locationTotals, fn (BigDecimal $sum, string $amount): BigDecimal => $sum->plus(BigDecimal::of($amount)), BigDecimal::zero());

        return [
            'id' => (int) $product->id,
            'name' => $product->name,
            'brand' => $product->brand?->name,
            'category' => $product->category?->name,
            'sku' => $product->default_sku,
            'images' => $product->images->map(fn ($image): string => app(CommercialMedia::class)->publicUrl($image->path, 'products/'))->values()->all(),
            'locations' => $locations,
            'matrix' => $matrix,
            'unknown' => $unknown,
            'location_totals' => $locationTotals,
            'total_available' => (string) $totalAvailable->toScale(4),
        ];
    }

    private function authorizeView(User $actor, int $currentLocationId): void
    {
        abort_unless(app(PosAccess::class)->can($actor, PosPermissions::STOCK_EXPLORER_VIEW), 403);
        app(PosAccess::class)->authorize($actor, PosPermissions::VIEW, $currentLocationId);
        abort_unless(app(PosAccess::class)->can($actor, PosPermissions::STOCK_EXPLORER_LOCATION_VIEW), 403);
    }

    public function filterOptions(User $actor, int $currentLocationId): array
    {
        $this->authorizeView($actor, $currentLocationId);

        return app(ReadModelCache::class)->remember('pos', ['stock_explorer_filters_v1', $currentLocationId], fn (): array => [
            'brands' => Brand::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($row): array => ['id' => (int) $row->id, 'name' => $row->name])->all(),
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($row): array => ['id' => (int) $row->id, 'name' => $row->name])->all(),
            'sizes' => Size::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($row): array => ['id' => (int) $row->id, 'name' => $row->name])->all(),
            'colors' => Color::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($row): array => ['id' => (int) $row->id, 'name' => $row->name])->all(),
        ]);
    }
}
