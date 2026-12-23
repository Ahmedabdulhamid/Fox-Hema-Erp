@php
    $lineDetails = collect($lines)->keyBy(fn (array $line): string => 'v'.$line['variant_id'])->all();
@endphp

@if ($lines !== [])
    <div
        class="fox-transfer-selected"
        x-data="{
            items: $wire.entangle('selectedTransferItems'),
            rows: @js($lineDetails),
            detail(line, key) {
                const row = this.rows['v' + String(line.variant_id)];
                return row ? row[key] : '';
            },
            totalPieces() {
                return (this.items || []).reduce((total, line) => total + (Number(line.requested_quantity) || 0), 0);
            },
            invalidQuantity(line) {
                const quantity = Number(line.requested_quantity);
                return !Number.isSafeInteger(quantity) || quantity < 1;
            },
            exceedsAvailable(line) {
                return Number(line.requested_quantity) > Number(this.detail(line, 'available') || 0);
            },
            quantityError(line) {
                if (this.invalidQuantity(line)) {
                    return @js(__('stock_transfer.validation.invalid_quantity'));
                }
                return @js(__('stock_transfer.validation.requested_exceeds_available', ['available' => ':available']))
                    .replace(':available', this.detail(line, 'available_display'));
            },
            formatQuantity(value) {
                return new Intl.NumberFormat(document.documentElement.lang || undefined, {
                    maximumFractionDigits: 0,
                }).format(value || 0);
            },
        }"
    >
        <p x-show="!(items || []).length" x-cloak class="fox-transfer-empty">
            {{ __('stock_transfer.ui.no_selected_items') }}
        </p>
        <div class="fox-transfer-summary">
            <article class="fox-transfer-summary__card">
                <span>{{ __('stock_transfer.ui.total_variants') }}</span>
                <strong x-text="(items || []).length"></strong>
            </article>
            <article class="fox-transfer-summary__card">
                <span>{{ __('stock_transfer.ui.total_pieces') }}</span>
                <strong x-text="formatQuantity(totalPieces())"></strong>
            </article>
        </div>

        <div class="fox-transfer-table-wrap">
            <table class="fox-transfer-table">
                <thead>
                    <tr>
                        <th>{{ __('stock_transfer.ui.product') }}</th>
                        <th>{{ __('stock_transfer.ui.brand') }}</th>
                        <th>{{ __('stock_transfer.ui.color') }}</th>
                        <th>{{ __('stock_transfer.ui.size') }}</th>
                        <th>{{ __('stock_transfer.ui.sku') }}</th>
                        <th>{{ __('stock_transfer.ui.available') }}</th>
                        <th>{{ __('stock_transfer.ui.requested_quantity') }}</th>
                        <th><span class="sr-only">{{ __('stock_transfer.ui.remove') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(line, index) in (items || [])" :key="line.variant_id">
                        <tr>
                            <td>
                                <strong x-text="detail(line, 'product')"></strong>
                                <label class="fox-transfer-line-notes">
                                    <span>{{ __('Line notes') }}</span>
                                    <input type="text" maxlength="10000" x-model="line.notes">
                                </label>
                            </td>
                            <td x-text="detail(line, 'brand')"></td>
                            <td>
                                <span class="fox-transfer-inline-color">
                                    <span
                                        class="fox-transfer-color__swatch"
                                        x-bind:style="'background-color: ' + (detail(line, 'hex') || '#D1D5DB')"
                                        aria-hidden="true"
                                    ></span>
                                    <span x-text="detail(line, 'color')"></span>
                                </span>
                            </td>
                            <td x-text="detail(line, 'size')"></td>
                            <td class="fox-transfer-table__sku" x-text="detail(line, 'sku')"></td>
                            <td x-text="detail(line, 'available_display')"></td>
                            <td>
                                <input
                                    type="number"
                                    min="1"
                                    step="1"
                                    inputmode="numeric"
                                    x-model="line.requested_quantity"
                                    x-bind:aria-invalid="invalidQuantity(line) || exceedsAvailable(line)"
                                    x-bind:class="invalidQuantity(line) || exceedsAvailable(line) ? 'is-invalid' : ''"
                                >
                                <p
                                    class="fox-transfer-error"
                                    x-show="invalidQuantity(line) || exceedsAvailable(line)"
                                    x-text="quantityError(line)"
                                    x-cloak
                                ></p>
                            </td>
                            <td>
                                <button
                                    type="button"
                                    class="fox-transfer-remove"
                                    x-on:click.prevent="items.splice(index, 1)"
                                    x-bind:aria-label="@js(__('stock_transfer.ui.remove')) + ' ' + detail(line, 'size')"
                                    title="{{ __('stock_transfer.ui.remove') }}"
                                >
                                    <x-filament::icon icon="heroicon-o-trash" class="h-4 w-4" />
                                </button>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        <div class="fox-transfer-mobile-list">
            <template x-for="(line, index) in (items || [])" :key="line.variant_id">
                <article class="fox-transfer-mobile-card">
                    <div class="fox-transfer-mobile-card__heading">
                        <div>
                            <strong x-text="detail(line, 'product')"></strong>
                            <span x-text="detail(line, 'brand')"></span>
                        </div>
                        <button
                            type="button"
                            class="fox-transfer-remove"
                            x-on:click.prevent="items.splice(index, 1)"
                            x-bind:aria-label="@js(__('stock_transfer.ui.remove')) + ' ' + detail(line, 'size')"
                        >
                            <x-filament::icon icon="heroicon-o-trash" class="h-4 w-4" />
                        </button>
                    </div>
                    <div class="fox-transfer-mobile-card__details">
                        <span class="fox-transfer-inline-color">
                            <span
                                class="fox-transfer-color__swatch"
                                x-bind:style="'background-color: ' + (detail(line, 'hex') || '#D1D5DB')"
                                aria-hidden="true"
                            ></span>
                            <span x-text="detail(line, 'color')"></span>
                        </span>
                        <span>{{ __('stock_transfer.ui.size') }}: <strong x-text="detail(line, 'size')"></strong></span>
                        <span>{{ __('stock_transfer.ui.sku') }}: <strong x-text="detail(line, 'sku')"></strong></span>
                        <span>{{ __('stock_transfer.ui.available') }}: <strong x-text="detail(line, 'available_display')"></strong></span>
                    </div>
                    <label class="fox-transfer-mobile-card__quantity">
                        <span>{{ __('stock_transfer.ui.requested_quantity') }}</span>
                        <input
                            type="number"
                            min="1"
                            step="1"
                            inputmode="numeric"
                            x-model="line.requested_quantity"
                            x-bind:aria-invalid="invalidQuantity(line) || exceedsAvailable(line)"
                            x-bind:class="invalidQuantity(line) || exceedsAvailable(line) ? 'is-invalid' : ''"
                        >
                    </label>
                    <label class="fox-transfer-line-notes">
                        <span>{{ __('Line notes') }}</span>
                        <input type="text" maxlength="10000" x-model="line.notes">
                    </label>
                    <p
                        class="fox-transfer-error"
                        x-show="invalidQuantity(line) || exceedsAvailable(line)"
                        x-text="quantityError(line)"
                        x-cloak
                    ></p>
                </article>
            </template>
        </div>
    </div>
@else
    <p class="fox-transfer-empty">{{ __('stock_transfer.ui.no_selected_items') }}</p>
@endif
