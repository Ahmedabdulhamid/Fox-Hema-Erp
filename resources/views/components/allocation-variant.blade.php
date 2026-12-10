<span class="fox-variant-summary" data-allocation-color-id="{{ $variant?->color_id ?? $colorId ?? 'none' }}">
    <span>{{ $sizeName ?? $variant?->size?->name ?? __('No size') }}</span>
    <x-inventory-color :color="$variant?->color" :name="$colorName" />
</span>
