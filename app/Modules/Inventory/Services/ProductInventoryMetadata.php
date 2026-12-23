<?php

namespace App\Modules\Inventory\Services;

use App\Filament\ReadModelCache;
use App\Modules\Products\Models\Brand;
use App\Modules\Products\Models\Category;
use App\Modules\Products\Models\Color;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductImage;
use App\Modules\Products\Models\ProductVariant;
use App\Modules\Products\Models\Size;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

class ProductInventoryMetadata
{
    /** Only catalog attributes enter Redis. Balances and authorization are never stored here. */
    public function product(string $uuid): Product
    {
        $data = app(ReadModelCache::class)->remember('catalog', ['inventory-product', 'metadata-v1', $uuid], function () use ($uuid): array {
            $product = Product::with(['brand', 'category', 'images', 'variants.color', 'variants.size', 'variants.images'])->where('uuid', $uuid)->firstOrFail();

            return ['product' => $product->getAttributes(), 'brand' => $product->brand?->getAttributes(),
                'category' => $product->category?->getAttributes(), 'images' => $product->images->map->getAttributes()->all(),
                'variants' => $product->variants->map(fn (ProductVariant $variant): array => [
                    'attributes' => $variant->getAttributes(), 'color' => $variant->color?->getAttributes(),
                    'size' => $variant->size?->getAttributes(), 'images' => $variant->images->map->getAttributes()->all(),
                ])->all()];
        }, ttl: 300);
        $product = (new Product)->newFromBuilder($data['product']);
        $product->setRelation('brand', $data['brand'] === null ? null : (new Brand)->newFromBuilder($data['brand']));
        $product->setRelation('category', $data['category'] === null ? null : (new Category)->newFromBuilder($data['category']));
        $product->setRelation('images', ProductImage::hydrate($data['images']));
        $variants = new Collection;
        foreach ($data['variants'] as $row) {
            $variant = (new ProductVariant)->newFromBuilder($row['attributes']);
            $variant->setRelation('color', $row['color'] === null ? null : (new Color)->newFromBuilder($row['color']));
            $variant->setRelation('size', $row['size'] === null ? null : (new Size)->newFromBuilder($row['size']));
            $variant->setRelation('images', ProductImage::hydrate($row['images']));
            $variants->push($variant);
        }
        $product->setRelation('variants', $variants->keyBy('id'));

        return $product;
    }

    public function decorate(ProductVariant $variant, Product $product): ProductVariant
    {
        $metadata = $product->variants->get($variant->id);
        $variant->setRelation('product', $product);
        $variant->setRelation('color', $metadata?->color);
        $variant->setRelation('size', $metadata?->size);
        $variant->setRelation('images', $metadata?->images ?? new Collection);

        return $variant;
    }

    /** @param Collection<int, ProductVariant> $variants
     * @return array<string, mixed>
     */
    public function matrix(Collection $variants, string $metric, int $page): array
    {
        $field = match ($metric) {
            'reserved' => 'quantity_reserved', 'on_hand' => 'quantity_on_hand', default => 'quantity_available'
        };
        $normal = $variants->whereNull('unallocated_product_id');
        $groups = $normal->sortBy('color_id')->groupBy(fn (ProductVariant $variant): int => $variant->color_id ?? 0);
        $colors = new LengthAwarePaginator($groups->keys()->forPage($page, 12)->map(fn (int $id): object => (object) ['color_id' => $id ?: null]), $groups->count(), 12, $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'colorsPage']);
        $sizes = $normal->pluck('size')->filter()->unique('id')->sortBy([['sort_order', 'asc'], ['name', 'asc']])->pluck('name', 'id')->all();
        if ($normal->contains(fn (ProductVariant $variant): bool => $variant->size_id === null)) {
            $sizes = [0 => __('No size')] + $sizes;
        }
        $rows = [];
        foreach ($groups->forPage($page, 12) as $group) {
            $cells = [];
            $total = BigDecimal::zero();
            foreach ($group as $variant) {
                $cells[$variant->size_id ?? 0][] = $variant;
                $total = $total->plus($variant->$field ?? '0');
            }
            $rows[] = ['label' => $group->first()->color?->name ?? __('No color'), 'hex' => $group->first()->color?->hex_code, 'cells' => $cells, 'total' => (string) $total];
        }
        $columns = [];
        $grand = BigDecimal::zero();
        foreach ($normal as $variant) {
            $size = $variant->size_id ?? 0;
            $columns[$size] = (string) BigDecimal::of($columns[$size] ?? '0')->plus($variant->$field ?? '0');
            $grand = $grand->plus($variant->$field ?? '0');
        }

        return ['rows' => $rows, 'sizes' => $sizes, 'columns' => $columns, 'total' => (string) $grand,
            'colors' => $colors, 'field' => $field, 'unallocated' => $variants->whereNotNull('unallocated_product_id')];
    }
}
