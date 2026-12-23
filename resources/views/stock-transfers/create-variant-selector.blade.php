@if ($colors !== [])
    <div
        class="fox-transfer-selector"
        x-data="{
            selectedColor: $wire.entangle('selectorColorId'),
            quantities: $wire.entangle('selectorQuantities'),
            commonQuantity: '',
            colors: @js($colors),
            init() {
                if (!this.quantities || Array.isArray(this.quantities)) {
                    this.quantities = {};
                }
                if (!this.selectedColor && this.colors.length) {
                    this.selectedColor = this.colors[0].id;
                }
            },
            activeColor() {
                return this.colors.find((color) => color.id === this.selectedColor) || null;
            },
            validQuantity(value) {
                return /^\d+$/.test(String(value)) && Number.isSafeInteger(Number(value));
            },
            applyToAll() {
                const color = this.activeColor();
                if (!color || !this.validQuantity(this.commonQuantity)) {
                    return;
                }
                for (const variant of color.variants) {
                    this.quantities[String(variant.id)] = String(this.commonQuantity);
                }
            },
        }"
    >
        <div class="fox-transfer-selector__heading">
            <h3>{{ __('stock_transfer.ui.choose_color') }}</h3>
            <p>{{ __('stock_transfer.ui.color_size_help') }}</p>
        </div>

        <div class="fox-transfer-colors" role="group" aria-label="{{ __('stock_transfer.ui.choose_color') }}">
            @foreach ($colors as $color)
                <button
                    type="button"
                    class="fox-transfer-color"
                    x-on:click="selectedColor = @js($color['id'])"
                    x-bind:aria-pressed="selectedColor === @js($color['id'])"
                    x-bind:class="selectedColor === @js($color['id']) ? 'is-selected' : ''"
                >
                    <span
                        class="fox-transfer-color__swatch"
                        style="background-color: {{ $color['hex'] ?? '#D1D5DB' }}"
                        aria-hidden="true"
                    ></span>
                    <span class="fox-transfer-color__name">{{ $color['name'] }}</span>
                    <span class="fox-transfer-color__count">{{ count($color['variants']) }}</span>
                </button>
            @endforeach
        </div>
        @error('selectorColorId')
            <p class="fox-transfer-error" role="alert">{{ $message }}</p>
        @enderror

        <div class="fox-transfer-apply-all">
            <label class="fox-transfer-apply-all__field">
                <span>{{ __('stock_transfer.ui.common_quantity') }}</span>
                <input
                    type="number"
                    min="0"
                    step="1"
                    inputmode="numeric"
                    x-model="commonQuantity"
                    x-bind:aria-invalid="commonQuantity !== '' && !validQuantity(commonQuantity)"
                >
            </label>
            <x-filament::button
                type="button"
                color="gray"
                icon="heroicon-o-arrow-path"
                x-on:click="applyToAll()"
                x-bind:disabled="!activeColor() || !validQuantity(commonQuantity)"
            >
                {{ __('stock_transfer.ui.apply_to_all') }}
            </x-filament::button>
        </div>

        @error('selectorQuantities')
            <p class="fox-transfer-error" role="alert">{{ $message }}</p>
        @enderror

        @foreach ($colors as $color)
            <section
                class="fox-transfer-sizes"
                x-show="selectedColor === @js($color['id'])"
                x-cloak
                aria-label="{{ __('stock_transfer.ui.sizes_for_color', ['color' => $color['name']]) }}"
            >
                <div class="fox-transfer-sizes__heading">
                    <h4>{{ __('stock_transfer.ui.sizes_for_color', ['color' => $color['name']]) }}</h4>
                    <span>{{ count($color['variants']) }} {{ __('stock_transfer.ui.variants') }}</span>
                </div>
                <div class="fox-transfer-size-grid">
                    @foreach ($color['variants'] as $variant)
                        <article class="fox-transfer-size-card">
                            <div class="fox-transfer-size-card__top">
                                <strong>{{ $variant['size'] }}</strong>
                                <span class="fox-transfer-size-card__sku">{{ $variant['sku'] }}</span>
                            </div>
                            <p class="fox-transfer-size-card__available {{ (float) $variant['available'] > 0 ? '' : 'is-empty' }}">
                                {{ __('stock_transfer.ui.available') }}:
                                <strong>{{ $variant['available_display'] }}</strong>
                            </p>
                            @if ((float) $variant['available'] <= 0)
                                <p class="fox-transfer-size-card__out-of-stock">{{ __('stock_transfer.ui.out_of_stock') }}</p>
                            @endif
                            <label class="fox-transfer-size-card__quantity">
                                <span>{{ __('stock_transfer.ui.requested_quantity') }}</span>
                                <input
                                    type="number"
                                    min="0"
                                    step="1"
                                    inputmode="numeric"
                                    x-model="quantities['{{ $variant['id'] }}']"
                                    x-bind:aria-invalid="quantities['{{ $variant['id'] }}'] !== undefined && (!validQuantity(quantities['{{ $variant['id'] }}']) || Number(quantities['{{ $variant['id'] }}']) > Number(@js($variant['available'])))"
                                >
                            </label>
                            <p
                                class="fox-transfer-error"
                                x-show="quantities['{{ $variant['id'] }}'] !== undefined && !validQuantity(quantities['{{ $variant['id'] }}'])"
                                x-cloak
                            >{{ __('stock_transfer.validation.invalid_quantity') }}</p>
                            <p
                                class="fox-transfer-error"
                                x-show="validQuantity(quantities['{{ $variant['id'] }}']) && Number(quantities['{{ $variant['id'] }}']) > Number(@js($variant['available']))"
                                x-cloak
                            >{{ __('stock_transfer.validation.requested_exceeds_available', ['available' => $variant['available_display']]) }}</p>
                            @error('selectorQuantities.'.$variant['id'])
                                <p class="fox-transfer-error" role="alert">{{ $message }}</p>
                            @enderror
                        </article>
                    @endforeach
                </div>
            </section>
        @endforeach

        <div class="fox-transfer-selector__actions">
            <x-filament::button
                type="button"
                icon="heroicon-o-plus"
                wire:click="addSelectorVariants"
                wire:loading.attr="disabled"
                wire:target="addSelectorVariants"
            >
                {{ __('stock_transfer.ui.add_selected_sizes') }}
            </x-filament::button>
            <span wire:loading wire:target="addSelectorVariants" class="fox-transfer-loading">
                {{ __('stock_transfer.ui.adding_sizes') }}
            </span>
        </div>
    </div>
@elseif (filled($this->data['from_location_id'] ?? null) && filled($this->data['product_id'] ?? null))
    <p class="fox-transfer-empty">{{ __('stock_transfer.ui.no_variants') }}</p>
@else
    <p class="fox-transfer-empty">{{ __('stock_transfer.ui.select_source_brand_product') }}</p>
@endif
