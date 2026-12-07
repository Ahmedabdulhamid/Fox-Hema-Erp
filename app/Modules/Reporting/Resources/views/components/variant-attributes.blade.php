@props(['product' => null, 'brand' => null, 'color' => null, 'hex' => null, 'size' => null])

@php
    $missing = __('reporting.variant_fields.missing');
    $productName = filled($product) ? $product : $missing;
    $displayProductName = filled($product) ? \Illuminate\Support\Str::limit($productName, 40, '...') : $productName;
    $brandName = filled($brand) ? $brand : $missing;
    $colorName = filled($color) ? $color : $missing;
    $sizeName = filled($size) ? $size : $missing;
@endphp

<span class="reporting-product-variant">
    <strong class="reporting-product-variant__name" title="{{ $productName }}">{{ $displayProductName }}</strong>
    <span class="reporting-variant-attributes">
        <span>{{ $brandName }}</span>
        <span class="reporting-variant-attributes__separator" aria-hidden="true">|</span>
        <x-inventory-color :name="$colorName" :hex="$hex" />
        <span class="reporting-variant-attributes__separator" aria-hidden="true">|</span>
        <span>{{ $sizeName }}</span>
    </span>
</span>
