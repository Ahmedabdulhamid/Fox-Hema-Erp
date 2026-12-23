@php
    $variantImageUrl = $variant
        ? app(\App\Modules\Products\Services\CommercialMedia::class)->variantUrl($variant, 128)
        : null;
@endphp
<span class="fox-variant-summary" data-allocation-color-id="{{ $variant?->color_id ?? $colorId ?? 'none' }}">
    @if ($variantImageUrl && $variantImageUrl !== asset('images/product-placeholder.svg'))
        <img class="allocation-variant-image" src="{{ $variantImageUrl }}" alt="" loading="lazy" decoding="async" width="48" height="40">
    @endif
    <span>{{ $sizeName ?? $variant?->size?->name ?? __('No size') }}</span>
    <x-inventory-color :color="$variant?->color" :name="$colorName" />
</span>
