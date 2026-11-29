@php
    $snapshot = $item->commercial_snapshot ?? [];
    $variant = $item->variant;
    $media = app(\App\Modules\Products\Services\CommercialMedia::class);
    $placeholder = asset('images/product-placeholder.svg');
    $variantImagePath = $snapshot['variant_image'] ?? $variant?->images
        ->where('disk', 'public')->sortBy('sort_order')->sortByDesc('is_primary')->first()?->path;
    $productImagePath = $snapshot['product_image'] ?? $variant?->product?->images
        ->whereNull('product_variant_id')->where('disk', 'public')->sortBy('sort_order')->sortByDesc('is_primary')->first()?->path;
    $imageUrl = $media->publicUrl($variantImagePath, 'products/');
    if ($imageUrl === $placeholder) {
        $imageUrl = $media->publicUrl($productImagePath, 'products/');
    }
    $productName = $snapshot['product_name'] ?? $item->description ?? $variant?->product?->name ?? __('Product');
    $color = $snapshot['color'] ?? $variant?->color?->name;
    $size = $snapshot['size'] ?? $variant?->size?->name;
    $sku = $snapshot['sku'] ?? $variant?->sku;
@endphp
<div class="fox-product-identity">
    <img src="{{ $imageUrl }}" alt="{{ $productName }}" loading="lazy" width="48" height="48">
    <div>
        <strong>{{ $productName }}</strong>
        <small>
            @if (filled($sku))
                <bdi>{{ __('invoices.sku') }}: {{ $sku }}</bdi>
            @endif
            @if (filled($color))
                · {{ __('invoices.color') }}: {{ $color }}
            @endif
            @if (filled($size))
                · {{ __('invoices.size') }}: {{ $size }}
            @endif
        </small>
    </div>
</div>
