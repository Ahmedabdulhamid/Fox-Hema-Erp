@php
    use App\Models\QuantityFormatter;

    $items = collect($getState() ?? []);
    $groups = $items->groupBy(fn (array $item): string => (string) ($item['product_id'] ?? $item['product']));
    $eligibleCount = $items->filter(fn (array $item): bool => (float) ($item['maximum'] ?? 0) > 0)->count();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        class="space-y-4"
        x-data="{
            items: $wire.entangle(@js($getStatePath())).live,
            showUnavailable: false,
            number(value) {
                const number = Number(value || 0);
                return Number.isFinite(number) ? new Intl.NumberFormat('en-US', { maximumFractionDigits: 4 }).format(number) : '0';
            },
            totalQuantity() {
                return (this.items || []).reduce((total, item) => total + Number(item.quantity || 0), 0);
            },
            totalValue() {
                return (this.items || []).reduce((total, item) => total + (Number(item.quantity || 0) * Number(item.unit_value || 0)), 0);
            },
        }"
    >
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('supplier_returns.eligible_variants') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('supplier_returns.eligible_count', ['count' => $eligibleCount]) }}</p>
            </div>

            @if ($items->contains(fn (array $item): bool => (float) ($item['maximum'] ?? 0) <= 0))
                <button type="button" class="inline-flex items-center gap-2 self-start text-sm font-medium text-primary-600 transition hover:text-primary-500 dark:text-primary-400" x-on:click="showUnavailable = ! showUnavailable">
                    <x-filament::icon icon="heroicon-m-eye" class="h-4 w-4" />
                    <span x-text="showUnavailable ? @js(__('supplier_returns.hide_unavailable')) : @js(__('supplier_returns.show_unavailable'))"></span>
                </button>
            @endif
        </div>

        @forelse ($groups as $productItems)
            <section class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm ring-1 ring-gray-950/5 dark:border-white/10 dark:bg-gray-900 dark:ring-white/10">
                <header class="flex items-center justify-between gap-4 border-b border-gray-200 bg-gray-50/80 px-4 py-3 dark:border-white/10 dark:bg-white/5">
                    <p class="min-w-0 whitespace-normal break-words text-sm font-semibold text-gray-950 dark:text-white">{{ $productItems->first()['product'] }}</p>
                    <span class="shrink-0 rounded-full bg-primary-50 px-2.5 py-1 text-xs font-medium text-primary-700 dark:bg-primary-500/10 dark:text-primary-300">
                        {{ __('supplier_returns.eligible_count', ['count' => $productItems->filter(fn (array $item): bool => (float) ($item['maximum'] ?? 0) > 0)->count()]) }}
                    </span>
                </header>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[860px] text-sm">
                        <thead class="bg-gray-50 text-xs font-semibold text-gray-600 dark:bg-gray-950/40 dark:text-gray-300">
                            <tr>
                                <th class="px-4 py-2.5 text-start">{{ __('Color') }}</th>
                                <th class="px-3 py-2.5 text-start">{{ __('Size') }}</th>
                                <th class="px-3 py-2.5 text-center">{{ __('supplier_returns.on_hand') }}</th>
                                <th class="px-3 py-2.5 text-center">{{ __('supplier_returns.reserved') }}</th>
                                <th class="px-3 py-2.5 text-center">{{ __('supplier_returns.available') }}</th>
                                <th class="px-3 py-2.5 text-center">{{ __('supplier_returns.maximum') }}</th>
                                <th class="px-4 py-2.5 text-center">{{ __('supplier_returns.quantity') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($productItems as $index => $item)
                                @php $isAvailable = (float) ($item['maximum'] ?? 0) > 0; @endphp
                                <tr class="transition hover:bg-gray-50/70 dark:hover:bg-white/[0.025]" @if (! $isAvailable) x-show="showUnavailable" x-cloak @endif>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2.5">
                                            <span class="h-4 w-4 shrink-0 rounded-full border border-gray-300 shadow-sm dark:border-white/20" style="background-color: {{ $item['color_hex'] ?: 'transparent' }}"></span>
                                            <span class="font-medium text-gray-800 dark:text-gray-200">{{ $item['color'] }}</span>
                                        </div>
                                    </td>
                                    <td class="px-3 py-3 text-gray-700 dark:text-gray-300">{{ $item['size'] }}</td>
                                    <td class="px-3 py-3 text-center tabular-nums text-gray-700 dark:text-gray-300">{{ QuantityFormatter::format((string) $item['on_hand']) }}</td>
                                    <td class="px-3 py-3 text-center"><span class="inline-flex min-w-10 justify-center rounded-full bg-amber-50 px-2 py-1 tabular-nums text-amber-700 dark:bg-amber-500/10 dark:text-amber-300">{{ QuantityFormatter::format((string) $item['reserved']) }}</span></td>
                                    <td class="px-3 py-3 text-center"><span class="inline-flex min-w-10 justify-center rounded-full bg-emerald-50 px-2 py-1 font-medium tabular-nums text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300">{{ QuantityFormatter::format((string) $item['available']) }}</span></td>
                                    <td class="px-3 py-3 text-center font-semibold tabular-nums text-gray-900 dark:text-white">{{ QuantityFormatter::format((string) $item['maximum']) }}</td>
                                    <td class="px-4 py-2 text-center">
                                        <input
                                            type="number"
                                            min="0"
                                            max="{{ $item['maximum'] }}"
                                            step="1"
                                            inputmode="numeric"
                                            placeholder="0"
                                            aria-label="{{ __('supplier_returns.quantity') }}"
                                            x-model.number="items[{{ $index }}].quantity"
                                            @disabled(! $isAvailable)
                                            class="mx-auto block h-9 w-24 rounded-lg border border-gray-300 bg-white text-center font-semibold tabular-nums text-gray-950 shadow-sm outline-none transition placeholder:text-gray-400 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:text-gray-400 dark:border-white/15 dark:bg-gray-950 dark:text-white dark:disabled:bg-white/5"
                                        >
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @empty
            <div class="rounded-xl border border-dashed border-gray-300 px-6 py-10 text-center dark:border-white/15">
                <x-filament::icon icon="heroicon-o-cube" class="mx-auto h-8 w-8 text-gray-400" />
                <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('supplier_returns.no_eligible_variants') }}</p>
            </div>
        @endforelse

        @if ($items->isNotEmpty())
            <div class="rounded-xl border border-primary-200 bg-primary-50/70 px-4 py-3 dark:border-primary-500/20 dark:bg-primary-500/10">
                <div class="grid gap-3 sm:grid-cols-2 sm:divide-x sm:divide-gray-200 dark:sm:divide-white/10">
                    <div class="sm:px-4">
                        <p class="text-xs font-medium text-primary-700 dark:text-primary-300">{{ __('supplier_returns.total_quantity') }}</p>
                        <p class="mt-0.5 text-xl font-bold tabular-nums text-primary-800 dark:text-primary-200" x-text="number(totalQuantity())"></p>
                    </div>
                    <div class="sm:px-4">
                        <p class="text-xs font-medium text-primary-700 dark:text-primary-300">{{ __('supplier_returns.total_value') }}</p>
                        <p class="mt-0.5 text-xl font-bold tabular-nums text-primary-800 dark:text-primary-200"><span x-text="number(totalValue())"></span> <span class="text-sm font-semibold">{{ __('supplier_returns.currency') }}</span></p>
                    </div>
                </div>
            </div>
        @endif
    </div>
</x-dynamic-component>
