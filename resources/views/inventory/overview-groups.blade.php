<section class="fox-inventory-panel fox-inventory-overview-table" aria-label="{{ __('Products by location') }}">
    <div class="fox-inventory-scroll" tabindex="0" role="region" aria-label="{{ __('Products by location') }}">
        <table class="fox-smart-table">
            <thead>
                <tr>
                    <th scope="col">{{ __('Product') }}</th>
                    <th scope="col">{{ __('Location') }}</th>
                    <th scope="col">{{ __('On hand stock') }}</th>
                    <th scope="col">{{ __('Reserved') }}</th>
                    <th scope="col">{{ __('Available') }}</th>
                    <th scope="col">{{ __('Status') }}</th>
                    <th scope="col">{{ __('Actions') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($groups as $group)
                    <tr wire:key="inventory-overview-{{ $group->product_id }}-{{ $group->location_id }}">
                        <td>
                            <button type="button" class="fox-inventory-product-link" wire:click="mountAction('productDetails', { product: {{ $group->product_id }}, location: {{ $group->location_id }} })">
                                @include('components.inventory-product', ['variant' => $group->variant, 'grouped' => true, 'truncateName' => true])
                            </button>
                        </td>
                        <td>{{ $group->location_name }}</td>
                        @foreach (['quantity_on_hand', 'quantity_reserved', 'quantity_available'] as $quantity)
                            <td class="{{ $group->$quantity === null ? 'fox-overview-missing' : ((float) $group->$quantity === 0.0 ? 'fox-overview-zero' : '') }}">
                                <bdi>{{ $group->$quantity === null ? __('Missing balance') : \App\Models\QuantityFormatter::format((string) $group->$quantity) }}</bdi>
                            </td>
                        @endforeach
                        <td>
                            @if ($group->missing_balances)
                                <x-filament::badge color="gray">{{ __('Missing balance') }}</x-filament::badge>
                            @elseif ($group->pool)
                                <x-filament::badge :color="$group->pool->allocation_state === 'full' ? 'success' : 'warning'">{{ \App\Modules\Inventory\Livewire\AllocationStockTable::statuses()[$group->pool->allocation_state] }}</x-filament::badge>
                            @else
                                <x-filament::badge color="info">{{ __('Recorded stock') }}</x-filament::badge>
                            @endif
                        </td>
                        <td>
                            <div class="fox-inventory-row-actions">
                                <x-filament::button class="fox-inventory-details-action" color="gray" size="sm" wire:click="mountAction('productDetails', { product: {{ $group->product_id }}, location: {{ $group->location_id }} })">{{ __('View Details') }}</x-filament::button>
                                @if ($group->pool && app(\App\Modules\Inventory\Services\InventoryProductPresentation::class)->canAllocate(auth()->user(), $group->pool))
                                    <x-filament::button size="sm" tag="a" :href="\App\Modules\Inventory\Filament\Resources\SizeAllocations\SizeAllocationResource::getUrl('create', ['product' => $group->product_id, 'location' => $group->location_id])">{{ __('Allocate Now') }}</x-filament::button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="fox-inventory-empty">{{ __('No matching inventory records') }}<small>{{ __('Try another location or adjust your filters. No stock quantities have been changed.') }}</small></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <footer class="fox-overview-footer">
        <label>{{ __('inventory.overview.records_per_page') }}
            <x-filament::input.wrapper><x-filament::input.select wire:model.live="perPage">
                @foreach ([10, 25, 50] as $size)<option value="{{ $size }}">{{ $size }}</option>@endforeach
            </x-filament::input.select></x-filament::input.wrapper>
        </label>
        @if ($groups->lastPage() === 1)
            <p class="fox-pos-pagination-summary">{{ __('pos.pagination.range', ['from' => $groups->firstItem() ?? 0, 'to' => $groups->lastItem() ?? 0, 'total' => $groups->total()]) }}</p>
        @else
            <x-pos-pagination :page="$groups->currentPage()" :last-page="$groups->lastPage()" :total="$groups->total()" :per-page="$groups->perPage()" page-action="setPage" previous-action="previousPage" next-action="nextPage" :aria-label="__('Products by location')" />
        @endif
    </footer>
</section>
