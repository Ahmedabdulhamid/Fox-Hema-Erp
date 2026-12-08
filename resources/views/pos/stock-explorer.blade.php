<x-filament-panels::page>
    @php($currentSession = $this->currentSession)
    @php($quantity = \App\Models\QuantityFormatter::class)
    <div
        class="fox-pos-terminal fox-pos-stock-page"
        data-pos-terminal
        data-pos-stock-page
        dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}"
        lang="{{ app()->getLocale() }}"
        x-data="{
            moreOpen: false,
            filtersOpen: false,
            detailsOpen: @entangle('showDetails'),
            closeDialogs() { this.moreOpen = false; this.filtersOpen = false; },
        }"
        x-load-css="[@js(\Illuminate\Support\Facades\Vite::asset('resources/css/filament/admin/pos-terminal.css'))]"
        x-on:keydown.escape.window="closeDialogs(); if (detailsOpen) $wire.closeDetails()"
    >
        @include('pos.terminal-header', [
            'branding' => $branding,
            'presentation' => [
                'branch_name' => $currentSession?->location?->name ?? $this->branchName ?? '—',
                'cashier_name' => auth()->user()?->name ?? '—',
                'device_code' => $currentSession?->posDevice?->device_code ?? '—',
                'shift_code' => $currentSession?->display_code ?? __('pos.status.no_open_shift'),
                'opened_at' => $currentSession?->opened_at?->format('Y-m-d H:i') ?? '—',
                'status' => $currentSession?->status ? __('pos.status.'.$currentSession->status) : __('pos.status.no_open_shift'),
                'opening_cash' => $currentSession?->opening_cash !== null ? \App\Models\MoneyFormatter::amount($currentSession->opening_cash).' '.__('pos.currency') : '—',
            ],
            'canViewShifts' => \App\Modules\POS\Filament\Resources\PosSessions\PosSessionResource::canViewAny(),
            'administrationUrl' => $this->administrationUrl,
            'initiallyOffline' => false,
        ])

        @include('pos.terminal-navigation', ['navigationEnabled' => true, 'activeDestination' => 'stock-explorer'])

        <main class="fox-pos-stock-explorer" aria-labelledby="pos-stock-explorer-heading">
            <header class="fox-pos-stock-explorer-header">
                <div>
                    <p>{{ __('pos.stock_explorer.subtitle') }}</p>
                    <h2 id="pos-stock-explorer-heading">@svg('heroicon-o-magnifying-glass-circle') {{ __('pos.stock_explorer.title') }}</h2>
                </div>
                <div class="fox-pos-stock-explorer-context">
                    <span class="fox-pos-stock-explorer-location">@svg('heroicon-o-map-pin') {{ $this->branchName ?? '—' }}</span>
                    <span data-pos-online>{{ __('pos.stock_explorer.online') }}</span>
                    <span>{{ __('pos.stock_explorer.last_refresh') }}: <bdi>{{ $this->refreshedAt }}</bdi></span>
                    <button type="button" class="fox-pos-button" wire:click="refresh" wire:loading.attr="disabled">@svg('heroicon-o-arrow-path') {{ __('pos.stock_explorer.refresh') }}</button>
                </div>
            </header>

            <div class="fox-pos-location-overview" aria-label="{{ __('pos.stock_explorer.locations') }}">
                <button type="button" @class(['fox-pos-location-card', 'is-selected' => $this->selectedLocationId === null]) wire:click="selectLocation(null)">
                    @svg('heroicon-o-globe-alt')<span><strong>{{ __('pos.stock_explorer.all_locations') }}</strong><small>{{ __('pos.stock_explorer.locations') }}</small></span>
                </button>
                @foreach ($this->locations as $location)
                    <button type="button" @class(['fox-pos-location-card', 'is-current' => $location['is_current'], 'is-selected' => $this->selectedLocationId === $location['id']]) wire:click="selectLocation({{ $location['id'] }})">
                        @svg($location['type'] === 'warehouse' ? 'heroicon-o-building-storefront' : 'heroicon-o-building-office')
                        <span><strong>{{ $location['name'] }}</strong><small>{{ $location['is_current'] ? __('pos.stock_explorer.current_location') : __('pos.stock_explorer.location_types.'.$location['type']) }}</small></span>
                    </button>
                @endforeach
            </div>

            <div class="fox-pos-stock-explorer-toolbar">
                <label class="fox-pos-stock-explorer-unified-search">
                    @svg('heroicon-o-magnifying-glass')<span class="sr-only">{{ __('pos.stock_explorer.filters.unified_placeholder') }}</span>
                    <input type="search" wire:model.live.debounce.350ms="query" placeholder="{{ __('pos.stock_explorer.filters.unified_placeholder') }}" autofocus>
                    @if ($this->query !== '')<button type="button" wire:click="$set('query', '')" aria-label="{{ __('pos.stock_explorer.filters.clear') }}">@svg('heroicon-o-x-mark')</button>@endif
                </label>
                <select wire:model.live="brandId" aria-label="{{ __('pos.stock_explorer.filters.brand') }}"><option value="">{{ __('pos.stock_explorer.filters.all_brands') }}</option>@foreach ($this->filterOptions['brands'] as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach</select>
                <select wire:model.live="categoryId" aria-label="{{ __('pos.stock_explorer.filters.category') }}"><option value="">{{ __('pos.stock_explorer.filters.all_categories') }}</option>@foreach ($this->filterOptions['categories'] as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach</select>
                <select wire:model.live="sizeId" aria-label="{{ __('pos.fields.size') }}"><option value="">{{ __('pos.stock_explorer.filters.all_sizes') }}</option>@foreach ($this->filterOptions['sizes'] as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach</select>
                <select wire:model.live="colorId" aria-label="{{ __('pos.fields.color') }}"><option value="">{{ __('pos.stock_explorer.filters.all_colors') }}</option>@foreach ($this->filterOptions['colors'] as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach</select>
                <select wire:model.live="selectedLocationId" aria-label="{{ __('pos.stock_explorer.locations') }}"><option value="">{{ __('pos.stock_explorer.all_locations') }}</option>@foreach ($this->locations as $location)<option value="{{ $location['id'] }}">{{ $location['name'] }}</option>@endforeach</select>
                <select wire:model.live="availability" aria-label="{{ __('pos.stock_explorer.filters.availability') }}"><option value="all">{{ __('pos.stock_explorer.filters.all_products') }}</option><option value="available">{{ __('pos.stock_explorer.filters.available_products') }}</option><option value="out">{{ __('pos.stock_explorer.filters.out_of_stock_products') }}</option></select>
                <button type="button" class="fox-pos-button" wire:click="clearFilters">{{ __('pos.stock_explorer.filters.clear') }}</button>
                <button type="button" class="fox-pos-mobile-filter-button" x-on:click="filtersOpen = true">@svg('heroicon-o-adjustments-horizontal') {{ __('pos.stock_explorer.filters.title') }} @if ($this->activeFilterCount)<span>{{ $this->activeFilterCount }}</span>@endif</button>
                <div class="fox-pos-stock-explorer-view" aria-label="{{ __('pos.stock_explorer.title') }}">
                    <button type="button" @class(['is-selected' => $this->viewMode === 'grid']) wire:click="$set('viewMode', 'grid')" aria-label="{{ __('pos.stock_explorer.grid') }}" aria-pressed="{{ $this->viewMode === 'grid' ? 'true' : 'false' }}">@svg('heroicon-o-squares-2x2')</button>
                    <button type="button" @class(['is-selected' => $this->viewMode === 'list']) wire:click="$set('viewMode', 'list')" aria-label="{{ __('pos.stock_explorer.list') }}" aria-pressed="{{ $this->viewMode === 'list' ? 'true' : 'false' }}">@svg('heroicon-o-list-bullet')</button>
                </div>
            </div>

            <div class="fox-pos-stock-explorer-count"><strong>{{ $this->results['total'] }}</strong> {{ __('pos.stock_explorer.results') }}</div>
            @if ($this->results['items'] === [])
                <div class="fox-pos-stock-explorer-empty">@svg('heroicon-o-magnifying-glass')<strong>{{ __('pos.stock_explorer.no_results') }}</strong><span>{{ __('pos.stock_explorer.no_results_hint') }}</span></div>
            @else
                <div @class(['fox-pos-stock-explorer-grid' => $this->viewMode === 'grid', 'fox-pos-stock-explorer-list' => $this->viewMode === 'list'])>
                    @foreach ($this->results['items'] as $product)
                        <article @class(['fox-pos-stock-explorer-card' => $this->viewMode === 'grid', 'fox-pos-stock-explorer-list-row' => $this->viewMode === 'list']) wire:key="stock-product-{{ $product['id'] }}">
                            <img src="{{ $product['image'] ?: asset('images/product-placeholder.svg') }}" alt="{{ $product['name'] }}" loading="lazy">
                            <div class="fox-pos-stock-explorer-card-body"><strong title="{{ $product['name'] }}">{{ $product['name'] }}</strong><small>{{ collect([$product['brand'], $product['category']])->filter()->join(' · ') }}</small>@if ($product['sku'])<small><bdi>{{ $product['sku'] }}</bdi></small>@endif
                                <span class="fox-pos-stock-explorer-price"><bdi>{{ \App\Models\MoneyFormatter::amount($product['price_min']) }} {{ __('pos.currency') }}</bdi></span>
                                <dl><div><dt>{{ __('pos.stock_explorer.available_quantity') }}</dt><dd><bdi>{{ $quantity::format($product['available_all']) }}</bdi> {{ __('pos.stock_explorer.units') }}</dd></div><div><dt>{{ __('pos.stock_explorer.location_count') }}</dt><dd>{{ $product['location_count'] }}</dd></div></dl>
                                <button type="button" class="fox-pos-button fox-pos-button--primary" wire:click="openDetails({{ $product['id'] }})" wire:loading.attr="disabled" wire:target="openDetails">{{ __('pos.stock_explorer.view_details') }}</button>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            @if ($this->results['last_page'] > 1)
                <nav class="fox-pos-pagination"><button type="button" wire:click="$set('resultPage', {{ max(1, $this->resultPage - 1) }})" @disabled($this->resultPage <= 1)>‹</button><span>{{ $this->resultPage }} / {{ $this->results['last_page'] }}</span><button type="button" wire:click="$set('resultPage', {{ min($this->results['last_page'], $this->resultPage + 1) }})" @disabled($this->resultPage >= $this->results['last_page'])>›</button></nav>
            @endif
        </main>

        <dialog class="fox-pos-mobile-filter-sheet" x-effect="if (filtersOpen && ! $el.open) $el.showModal(); if (! filtersOpen && $el.open) $el.close()" x-on:close="filtersOpen = false" x-on:click.self="filtersOpen = false">
            <header><h2>{{ __('pos.stock_explorer.filters.title') }}</h2><button type="button" x-on:click="filtersOpen = false">@svg('heroicon-o-x-mark')</button></header>
            <div class="fox-pos-mobile-filter-controls">
                <label>{{ __('pos.stock_explorer.filters.brand') }}<select wire:model="brandId"><option value="">{{ __('pos.stock_explorer.filters.all_brands') }}</option>@foreach ($this->filterOptions['brands'] as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach</select></label>
                <label>{{ __('pos.stock_explorer.filters.category') }}<select wire:model="categoryId"><option value="">{{ __('pos.stock_explorer.filters.all_categories') }}</option>@foreach ($this->filterOptions['categories'] as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach</select></label>
                <label>{{ __('pos.fields.size') }}<select wire:model="sizeId"><option value="">{{ __('pos.stock_explorer.filters.all_sizes') }}</option>@foreach ($this->filterOptions['sizes'] as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach</select></label>
                <label>{{ __('pos.fields.color') }}<select wire:model="colorId"><option value="">{{ __('pos.stock_explorer.filters.all_colors') }}</option>@foreach ($this->filterOptions['colors'] as $option)<option value="{{ $option['id'] }}">{{ $option['name'] }}</option>@endforeach</select></label>
                <label>{{ __('pos.stock_explorer.locations') }}<select wire:model="selectedLocationId"><option value="">{{ __('pos.stock_explorer.all_locations') }}</option>@foreach ($this->locations as $location)<option value="{{ $location['id'] }}">{{ $location['name'] }}</option>@endforeach</select></label>
                <label>{{ __('pos.stock_explorer.filters.availability') }}<select wire:model="availability"><option value="all">{{ __('pos.stock_explorer.filters.all_products') }}</option><option value="available">{{ __('pos.stock_explorer.filters.available_products') }}</option><option value="out">{{ __('pos.stock_explorer.filters.out_of_stock_products') }}</option></select></label>
            </div>
            <footer><button type="button" class="fox-pos-button" wire:click="clearFilters">{{ __('pos.stock_explorer.filters.clear') }}</button><button type="button" class="fox-pos-button fox-pos-button--primary" x-on:click="filtersOpen = false">{{ __('pos.stock_explorer.filters.apply') }}</button></footer>
        </dialog>

        @if ($this->showDetails && $this->details)
            @php($details = $this->details)
            <div class="fox-pos-modal-backdrop" wire:click.self="closeDetails">
                <section class="fox-pos-stock-explorer-drawer" role="dialog" aria-modal="true" aria-labelledby="pos-stock-matrix-heading">
                    <header class="fox-pos-drawer-heading"><div><p>{{ collect([$details['brand'], $details['category']])->filter()->join(' · ') }}</p><h2 id="pos-stock-matrix-heading">{{ $details['name'] }}</h2></div><button type="button" class="fox-pos-drawer-close" wire:click="closeDetails">@svg('heroicon-o-x-mark')</button></header>
                    <div class="fox-pos-stock-gallery">@forelse ($details['images'] as $image)<img src="{{ $image }}" alt="{{ $details['name'] }}" loading="lazy">@empty<img src="{{ asset('images/product-placeholder.svg') }}" alt="{{ $details['name'] }}">@endforelse</div>
                    <dl class="fox-pos-stock-explorer-summary"><div><dt>{{ __('pos.stock_explorer.sku') }}</dt><dd><bdi>{{ $details['sku'] ?: '—' }}</bdi></dd></div><div><dt>{{ __('pos.stock_explorer.total_available') }}</dt><dd><bdi>{{ $quantity::format($details['total_available']) }}</bdi></dd></div></dl>
                    <div class="fox-pos-stock-matrix-wrap"><table class="fox-pos-stock-matrix"><thead><tr><th>{{ __('pos.stock_explorer.variant') }}</th>@foreach ($details['locations'] as $location)<th @class(['is-current' => $location['is_current']])>{{ $location['name'] }}</th>@endforeach<th>{{ __('pos.stock_explorer.variant_total') }}</th></tr></thead><tbody>
                        @foreach ($details['matrix'] as $row)<tr><th><strong>{{ $row['size'] ?: ($row['color'] ?: __('pos.stock_explorer.standard_variant')) }}</strong>@if ($row['color'])<small>{{ $row['color'] }}</small>@endif</th>@foreach ($details['locations'] as $location)@php($cell = $row['cells'][$location['id']])<td @class(['is-current' => $location['is_current'], 'stock-low' => $cell['status'] === 'low', 'stock-out' => $cell['status'] === 'out'])><strong><bdi>{{ $quantity::format($cell['available']) }}</bdi></strong><small>{{ __('pos.stock_explorer.on_hand') }} <bdi>{{ $quantity::format($cell['on_hand']) }}</bdi></small></td>@endforeach<td><strong><bdi>{{ $quantity::format($row['total_available']) }}</bdi></strong></td></tr>@endforeach
                    </tbody><tfoot><tr><th>{{ __('pos.stock_explorer.location_total') }}</th>@foreach ($details['locations'] as $location)<td><strong><bdi>{{ $quantity::format($details['location_totals'][$location['id']]) }}</bdi></strong></td>@endforeach<td><strong><bdi>{{ $quantity::format($details['total_available']) }}</bdi></strong></td></tr></tfoot></table></div>
                    @if ($details['unknown'] !== [])<section class="fox-pos-unknown-stock"><h3>{{ __('pos.stock_explorer.unknown_size') }}</h3>@foreach ($details['unknown'] as $unknown)<div><strong>{{ __('pos.stock_explorer.unknown_not_sellable') }}</strong>@foreach ($details['locations'] as $location)<span>{{ $location['name'] }}: <bdi>{{ $quantity::format($unknown['by_location'][$location['id']]) }}</bdi></span>@endforeach</div>@endforeach</section>@endif
                </section>
            </div>
        @endif
    </div>
</x-filament-panels::page>
