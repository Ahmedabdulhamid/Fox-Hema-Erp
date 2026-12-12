<?php

namespace App\Modules\Products\Services;

use App\Filament\RequestDisplayData;
use App\Modules\Products\Models\Product;
use App\Modules\Products\Models\ProductImage;
use App\Modules\Products\Models\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class CommercialMedia
{
    public function publicUrl(?string $path, string $prefix): string
    {
        if ($path === null || ! str_starts_with($path, $prefix) || str_contains($path, '..') || str_contains($path, '\\')) {
            return asset('images/product-placeholder.svg');
        }

        $disk = Storage::disk('public');

        return RequestDisplayData::remember('commercial-media:'.json_encode([spl_object_id($disk), $path, $prefix], JSON_THROW_ON_ERROR),
            fn (): string => $disk->exists($path) ? $disk->url($path) : asset('images/product-placeholder.svg'));
    }

    public function variantUrl(?ProductVariant $variant, ?int $optimizedSize = null): string
    {
        if ($variant === null) {
            return asset('images/product-placeholder.svg');
        }

        $product = $variant->relationLoaded('product') ? $variant->getRelation('product') : null;
        $images = collect();
        if ($product instanceof Product && $product->relationLoaded('images')) {
            $images = $images->concat($product->images);
        }
        if ($variant->relationLoaded('images')) {
            $images = $images->concat($variant->images);
        }
        $images = $images->unique('id')->where('disk', 'public');
        $sameColorImages = $images->filter(function (ProductImage $image) use ($variant): bool {
            if ($image->product_variant_id === null) {
                return false;
            }
            if ((int) $image->product_variant_id === (int) $variant->id) {
                return true;
            }

            if (! $image->relationLoaded('variant')) {
                return false;
            }
            $imageColorId = $image->variant?->color_id;

            return $imageColorId === null
                ? $variant->color_id === null
                : (int) $imageColorId === (int) $variant->color_id;
        });
        $sharedKeys = $sameColorImages->groupBy(fn (ProductImage $image): string => $image->disk.'|'.$image->path)
            ->filter(fn (Collection $assignments): bool => $assignments->contains(fn (ProductImage $image): bool => (bool) $image->is_color_shared)
                || $assignments->pluck('product_variant_id')->unique()->count() > 1)
            ->keys()->flip();
        $customImages = $sameColorImages->where('product_variant_id', $variant->id)
            ->reject(fn (ProductImage $image): bool => $sharedKeys->has($image->disk.'|'.$image->path));
        $sharedImages = $sameColorImages->filter(fn (ProductImage $image): bool => $sharedKeys->has($image->disk.'|'.$image->path));
        $generalImages = $images->whereNull('product_variant_id');

        $path = $this->firstAvailablePath($customImages)
            ?? $this->firstAvailablePath($sharedImages)
            ?? $this->firstAvailablePath($this->ordered($generalImages->where('is_primary', true)))
            ?? $this->firstAvailablePath($generalImages);

        return $this->productImageUrl($path, $optimizedSize);
    }

    public function productUrl(Product $product, ?int $optimizedSize = null): string
    {
        return $this->productImageUrl($this->productPath($product), $optimizedSize);
    }

    public function productImagePath(?string $path, int $optimizedSize): ?string
    {
        if ($path === null) {
            return null;
        }

        return RequestDisplayData::remember(
            'commercial-media-optimized:'.json_encode([$path, $optimizedSize], JSON_THROW_ON_ERROR),
            fn (): string => app(ProductImageDerivatives::class)->availablePath('public', $path, $optimizedSize) ?? $path,
        );
    }

    private function productImageUrl(?string $path, ?int $optimizedSize): string
    {
        if ($optimizedSize !== null) {
            $path = $this->productImagePath($path, $optimizedSize);
        }

        return $this->publicUrl($path, 'products/');
    }

    public function productPath(Product $product): ?string
    {
        $images = $this->imagesForProduct($product);
        $generalImages = $images->where('disk', 'public')->whereNull('product_variant_id');

        return $this->firstAvailablePath($this->ordered($generalImages->where('is_primary', true)))
            ?? $this->firstAvailablePath($generalImages)
            ?? $this->firstAvailablePath($images->where('disk', 'public')->whereNotNull('product_variant_id')
                ->reject(fn (ProductImage $image): bool => $image->relationLoaded('variant') && $image->variant?->isUnallocated())
                ->sort(fn (ProductImage $left, ProductImage $right): int => (int) $left->product_variant_id <=> (int) $right->product_variant_id
                    ?: $left->sort_order <=> $right->sort_order
                    ?: $left->id <=> $right->id));
    }

    /** @return list<string> */
    public function productGalleryPaths(Product $product): array
    {
        $images = $this->imagesForProduct($product)->where('disk', 'public');
        $generalPaths = $this->availablePaths($this->ordered($images->whereNull('product_variant_id')));
        if ($generalPaths !== []) {
            return $generalPaths;
        }

        $variantImages = $images->whereNotNull('product_variant_id')
            ->reject(fn (ProductImage $image): bool => $image->relationLoaded('variant') && $image->variant?->isUnallocated())
            ->sort(fn (ProductImage $left, ProductImage $right): int => (int) $left->product_variant_id <=> (int) $right->product_variant_id
                ?: $left->sort_order <=> $right->sort_order
                ?: $left->id <=> $right->id);
        $path = $this->firstAvailablePath($variantImages);

        return $path === null ? [] : [$path];
    }

    private function imagesForProduct(Product $product): Collection
    {
        return $product->relationLoaded('images')
            ? $product->images
            : $product->images()->where('disk', 'public')->with('variant:id,product_id,color_id,unallocated_product_id')->get();
    }

    private function ordered(Collection $images): Collection
    {
        return $images->sort(fn (ProductImage $left, ProductImage $right): int => (int) $right->is_primary <=> (int) $left->is_primary
            ?: $left->sort_order <=> $right->sort_order
            ?: $left->id <=> $right->id);
    }

    private function firstAvailablePath(Collection $images): ?string
    {
        foreach ($this->ordered($images) as $image) {
            if ($this->publicUrl($image->path, 'products/') !== asset('images/product-placeholder.svg')) {
                return $image->path;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function availablePaths(Collection $images): array
    {
        $paths = [];
        foreach ($images as $image) {
            if ($this->publicUrl($image->path, 'products/') !== asset('images/product-placeholder.svg')) {
                $paths[] = $image->path;
            }
        }

        return $paths;
    }
}
