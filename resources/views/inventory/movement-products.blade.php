<div class="fox-inventory-movement-workspace">
    <x-inventory-filter-toolbar :count="$this->getTable()->getActiveFiltersCount()">
        @include('inventory.workspace-filters')
        <x-slot:actions>
            <label class="fox-smart-sort"><span class="fi-sr-only">{{ __('Sort by') }}</span><x-filament::input.wrapper><x-filament::input.select wire:model.live="movementSort">@foreach (['latest' => 'Latest movement', 'oldest' => 'Oldest movement', 'incoming' => 'Incoming quantity', 'outgoing' => 'Outgoing quantity'] as $value => $label)<option value="{{ $value }}">{{ __($label) }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
            <label class="fox-smart-sort"><span class="fi-sr-only">{{ __('Records per page') }}</span><x-filament::input.wrapper><x-filament::input.select wire:model.live="movementPerPage">@foreach ([10, 25, 50] as $perPage)<option value="{{ $perPage }}">{{ $perPage }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>
        </x-slot:actions>
    </x-inventory-filter-toolbar>
    @php($groups = $this->movementProducts())
    <section class="fox-inventory-panel fox-stock-movements-table">
        <div class="fox-inventory-scroll" tabindex="0" role="region" aria-label="{{ __('Stock Movements') }}">
            <table class="fox-smart-table">
                <thead><tr><th>{{ __('Product') }}</th><th>{{ __('inventory.overview.matching_variants') }}</th><th>{{ __('Location') }}</th><th>{{ __('Incoming quantity') }}</th><th>{{ __('Outgoing quantity') }}</th><th>{{ __('Latest movement') }}</th><th>{{ __('Actions') }}</th></tr></thead>
                <tbody>@forelse ($groups as $group)
                    <tr wire:key="movement-product-{{ $group->product_id }}-{{ $group->location_id }}">
                        <td><button class="fox-inventory-product-link" type="button" wire:click="mountAction('movementHistory', { product: {{ $group->product_id }}, location: {{ $group->location_id }} })">@include('components.inventory-product', ['variant' => $group->variant, 'grouped' => true, 'truncateName' => true])</button></td>
                        <td><bdi>{{ $group->variant_count }}</bdi></td>
                        <td>{{ $group->location_name }}</td>
                        <td><span class="fox-inventory-quantity fox-inventory-quantity-in"><bdi>+{{ \App\Models\QuantityFormatter::format((string) $group->incoming) }}</bdi></span></td>
                        <td><span class="fox-inventory-quantity fox-inventory-quantity-out"><bdi>{{ (float) $group->outgoing > 0 ? '−' : '' }}{{ \App\Models\QuantityFormatter::format((string) $group->outgoing) }}</bdi></span></td>
                        <td><bdi>{{ substr((string) $group->latest_at, 0, 16) }}</bdi></td>
                        <td><x-filament::button class="fox-inventory-details-action" color="gray" size="sm" icon="heroicon-o-arrow-top-right-on-square" wire:click="mountAction('movementHistory', { product: {{ $group->product_id }}, location: {{ $group->location_id }} })">{{ __('View Details') }}</x-filament::button></td>
                    </tr>
                @empty<tr><td colspan="7" class="fox-inventory-empty">{{ __('No matching inventory records') }}</td></tr>@endforelse</tbody>
            </table>
        </div>
        <div class="fox-smart-pagination">
            @if ($groups->lastPage() === 1)
                <p class="fox-pos-pagination-summary">{{ __('pos.pagination.range', ['from' => $groups->firstItem() ?? 0, 'to' => $groups->lastItem() ?? 0, 'total' => $groups->total()]) }}</p>
            @else
                <x-pos-pagination :page="$groups->currentPage()" :last-page="$groups->lastPage()" :total="$groups->total()" :per-page="$groups->perPage()" page-action="setMovementPage" previous-action="previousMovementPage" next-action="nextMovementPage" :aria-label="__('Stock Movements')" />
            @endif
        </div>
    </section>
    <x-filament-actions::modals />
</div>
