@php
    $groups = collect($variants)->map(fn (array $variant, $index): array => [...$variant, '_index' => $index])
        ->groupBy(fn (array $variant): string => (string) ($variant['color_id'] ?? 'none'));
@endphp

<style>
    .fox-bulk-pricing .fox-bulk-panel {
        display: grid !important;
        grid-template-columns: minmax(0, 1fr);
        gap: 0.75rem;
    }

    .fox-bulk-pricing .fox-bulk-input {
        height: 42px !important;
        min-height: 42px !important;
        border: 1px solid rgb(203 213 225) !important;
        border-radius: 0.625rem !important;
        background: rgb(255 255 255) !important;
        padding: 0 3.5rem 0 0.75rem !important;
        box-shadow: 0 1px 2px rgb(15 23 42 / 0.06) !important;
    }

    .fox-bulk-pricing .fox-bulk-apply {
        height: 42px !important;
        min-height: 42px !important;
        border: 0 !important;
        border-radius: 0.625rem !important;
        background: #008f7a !important;
        color: white !important;
        box-shadow: none !important;
    }

    .fox-bulk-pricing .fox-bulk-apply:hover {
        background: #007b6a !important;
    }

    @media (min-width: 768px) {
        .fox-bulk-pricing .fox-bulk-panel {
            grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(10rem, 0.8fr);
            align-items: end;
        }
    }
</style>

<div class="fox-bulk-pricing space-y-3" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}" x-data="{
    statePath: @js($statePath),
    unifiedPricing: @js($unifiedPricing),
    async apply(indices, salePrice, referenceCost) {
        const updates = [];
        if (salePrice !== '') {
            for (const index of indices) {
                updates.push(this.$wire.set(`${this.statePath}.${index}.sale_price`, salePrice));
                updates.push(this.$wire.set(`${this.statePath}.${index}.has_custom_sale_price`, true));
            }
        }
        if (referenceCost !== '') {
            for (const index of indices) {
                updates.push(this.$wire.set(`${this.statePath}.${index}.cost_price`, referenceCost));
            }
        }
        await Promise.all(updates);
    }
}">
    <div class="flex items-end justify-between gap-3 border-b border-gray-200 pb-3 dark:border-white/10">
        <div>
            <div class="text-base font-semibold text-gray-950 dark:text-white">{{ __('product_lifecycle.bulk_variant_pricing') }}</div>
            <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('product_lifecycle.bulk_variant_pricing_help') }}</div>
        </div>
    </div>

    <div class="grid gap-3">
        @foreach ($groups as $colorId => $group)
            @php
                $first = $group->first();
                $indices = $group->pluck('_index')->values()->all();
                $colorName = $first['color_name'] ?? __('No color');
                $colorHex = $first['color_hex'] ?? null;
            @endphp
            <details class="group rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-white/5" wire:key="bulk-color-{{ $colorId }}" open>
                <summary class="flex min-h-16 cursor-pointer list-none items-center justify-between gap-4 px-4 py-3">
                    <span class="flex min-w-0 items-center gap-3 text-sm font-semibold text-gray-950 dark:text-white">
                        <span class="h-9 w-9 shrink-0 rounded-full border border-gray-300 shadow-inner dark:border-white/20" @if ($colorHex) style="background-color: {{ $colorHex }}" @endif></span>
                        <span class="truncate">{{ $colorName }}</span>
                        <span class="shrink-0 rounded-full bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-700 dark:bg-teal-400/10 dark:text-teal-300">{{ __('product_lifecycle.bulk_variant_count', ['count' => $group->count()]) }}</span>
                    </span>
                    <svg class="h-5 w-5 shrink-0 text-gray-500 transition-transform group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.938a.75.75 0 111.08 1.04l-4.25 4.51a.75.75 0 01-1.08 0l-4.25-4.51a.75.75 0 01.02-1.06z" clip-rule="evenodd" /></svg>
                </summary>
                <div class="fox-bulk-panel mx-3 mb-3 rounded-xl bg-teal-50/70 p-4 dark:bg-teal-400/5" x-data="{ sale: '', cost: '' }">
                    <label class="text-xs text-gray-600 dark:text-gray-300">
                        <span class="mb-1.5 block font-medium">{{ __('product_lifecycle.bulk_sale_price') }}</span>
                        <span class="relative block"><input x-model="sale" type="number" min="0" step="0.0001" placeholder="0.00" @if (! $canUpdatePrices) disabled @endif class="fox-bulk-input fi-input block w-full text-sm focus:border-teal-500 focus:ring-teal-500 disabled:cursor-not-allowed disabled:bg-gray-100"><span class="pointer-events-none absolute inset-y-0 end-3 flex items-center text-xs font-semibold text-gray-500">EGP</span></span>
                    </label>
                    @if ($canViewReferenceCost)
                        <label class="text-xs text-gray-600 dark:text-gray-300">
                            <span class="mb-1.5 block font-medium">{{ __('product_lifecycle.reference_cost') }}</span>
                            <span class="relative block"><input x-model="cost" type="number" min="0" step="0.0001" placeholder="0.00" @if (! $canUpdatePrices) disabled @endif class="fox-bulk-input fi-input block w-full text-sm focus:border-teal-500 focus:ring-teal-500 disabled:cursor-not-allowed disabled:bg-gray-100"><span class="pointer-events-none absolute inset-y-0 end-3 flex items-center text-xs font-semibold text-gray-500">EGP</span></span>
                        </label>
                    @endif
                    <button type="button" @click="apply(@js($indices), sale, cost)" @if (! $canUpdatePrices) disabled @endif class="fox-bulk-apply inline-flex items-center justify-center px-4 text-sm font-semibold transition focus:outline-none focus:ring-2 focus:ring-teal-500 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50">
                        {{ __('product_lifecycle.bulk_apply_color') }}
                    </button>
                </div>
            </details>
        @endforeach
    </div>
</div>
