<div class="space-y-6 p-4">
    <div>{{ $schema }}</div>

    @if ($canSaveVariants)
        <div class="flex justify-end">
            <x-filament::button
                wire:click="saveVariantEditor"
                wire:loading.attr="disabled"
                wire:target="saveVariantEditor"
                icon="heroicon-o-check"
            >
                {{ __('product_lifecycle.save_variants') }}
            </x-filament::button>
        </div>
    @endif

    @if ($unallocatedVariants !== [])
        <x-filament::section>
            <x-slot name="heading">{{ __('Unallocated pieces') }}</x-slot>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('Unallocated pieces are separate inventory identities, not sellable size/color combinations.') }}
            </p>

            <div class="mt-4 grid gap-3 md:grid-cols-2">
                @foreach ($unallocatedVariants as $variant)
                    <div class="rounded-xl border border-gray-200 p-4 dark:border-gray-700">
                        <div class="font-medium">{{ $variant->sku }}</div>
                        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Barcode') }}: {{ $variant->barcode ?: __('No barcode') }}
                        </div>
                        <div class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('product_lifecycle.stock_label') }}:
                            {{ \App\Models\QuantityFormatter::format((string) ($variant->stock_balances_sum_quantity_on_hand ?? 0)) }}
                        </div>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif
</div>
