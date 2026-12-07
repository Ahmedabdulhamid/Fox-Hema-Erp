@php($activeDestination = $activeDestination ?? 'sales')
@php($salesUrl = \App\Modules\POS\Filament\Pages\PosTerminal::getUrl(panel: 'admin'))
@php($returnsUrl = \App\Modules\POS\Filament\Pages\PosReturns::getUrl(panel: 'admin'))
<nav class="fox-pos-navigation" aria-label="{{ __('pos.ui.navigation') }}" wire:ignore.self>
    <a href="{{ $salesUrl }}" data-pos-nav="sales" @if ($activeDestination === 'sales') aria-current="page" @endif>@svg('heroicon-o-shopping-cart')<span>{{ __('pos.workspace.sales') }}</span></a>
    @if ($returnsOffline ?? false)
        <button type="button" data-pos-nav="returns" aria-haspopup="dialog" aria-controls="pos-returns-drawer" aria-expanded="false" wire:ignore>@svg('heroicon-o-arrow-uturn-left')<span>{{ __('pos.workspace.returns') }}</span></button>
    @elseif (app(\App\Modules\POS\Services\PosAccess::class)->can(auth()->user(), \App\Modules\POS\Services\PosPermissions::RETURNS)
        && app(\App\Modules\Sales\Services\SalesAccess::class)->allows(auth()->user(), \App\Modules\Sales\Services\SalesPermissions::INVOICES_VIEW))
        <a href="{{ $returnsUrl }}" data-pos-nav="returns" @if ($activeDestination === 'returns') aria-current="page" @endif>@svg('heroicon-o-arrow-uturn-left')<span>{{ __('pos.workspace.returns') }}</span></a>
    @endif
    @if (app(\App\Modules\POS\Services\PosAccess::class)->can(auth()->user(), \App\Modules\POS\Services\PosPermissions::STOCK_EXPLORER_VIEW))
        <a href="{{ \App\Modules\POS\Filament\Pages\PosStockExplorer::getUrl(panel: 'admin') }}" data-pos-nav="stock-explorer" @if ($activeDestination === 'stock-explorer') aria-current="page" @endif>
            @svg('heroicon-o-magnifying-glass-circle')
            <span>{{ __('pos.stock_explorer.title') }}</span>
        </a>
    @endif
    @if (isset($cashRefundAction))
        <span data-pos-online-only>{{ $cashRefundAction }}</span>
    @endif
    @if (isset($cashInAction, $cashOutAction))
        <details class="fox-pos-cash-movements" data-pos-online-only>
            <summary>@svg('heroicon-o-banknotes')<span>{{ __('pos.actions.cash_movements') }}</span>@svg('heroicon-o-chevron-down')</summary>
            <div class="fox-pos-cash-movements-menu">
                <div class="fox-pos-cash-movement-option is-cash-in">{{ $cashInAction }}</div>
                <div class="fox-pos-cash-movement-option is-cash-out">{{ $cashOutAction }}</div>
            </div>
        </details>
    @endif
    <button type="button" data-pos-nav="more" class="fox-pos-mobile-more" aria-haspopup="dialog" aria-controls="pos-mobile-more" aria-expanded="false" x-on:click.stop="const menu = document.getElementById('pos-mobile-more'); if (menu && !menu.open) { menu.showModal(); $el.setAttribute('aria-expanded', 'true'); }">@svg('heroicon-o-ellipsis-horizontal')<span>{{ __('pos.workspace.more') }}</span></button>
    @if ($activeDestination === 'stock-explorer')
        <a href="{{ $salesUrl }}#history" data-pos-nav="history">@svg('heroicon-o-clock')<span>{{ __('pos.workspace.history') }}</span></a>
        <a href="{{ $salesUrl }}#sync" data-pos-nav="sync">@svg('heroicon-o-arrow-path')<span>{{ __('pos.workspace.sync') }}</span><i data-pos-sync-indicator aria-hidden="true"></i></a>
    @else
        <button type="button" data-pos-nav="history" aria-haspopup="dialog" aria-expanded="false" wire:ignore @disabled(! ($navigationEnabled ?? true))>@svg('heroicon-o-clock')<span>{{ __('pos.workspace.history') }}</span></button>
        <button type="button" data-pos-nav="sync" aria-haspopup="dialog" aria-controls="pos-sync-drawer" aria-expanded="false" wire:ignore @disabled(! ($navigationEnabled ?? true))>@svg('heroicon-o-arrow-path')<span>{{ __('pos.workspace.sync') }}</span><i data-pos-sync-indicator aria-hidden="true"></i></button>
    @endif
</nav>
<dialog id="pos-mobile-more" class="fox-pos-mobile-more-menu" data-pos-mobile-more-menu aria-labelledby="pos-mobile-more-heading" x-on:close="document.querySelector('[data-pos-nav=more]')?.setAttribute('aria-expanded', 'false')" x-on:click="if ($event.target === $el) $el.close()">
    <header><h2 id="pos-mobile-more-heading">{{ __('pos.workspace.more') }}</h2><button type="button" data-pos-dialog-close x-on:click="$el.closest('dialog').close()" aria-label="{{ __('pos.actions.close') }}">@svg('heroicon-o-x-mark')</button></header>
    @if ($activeDestination === 'stock-explorer')
        <a href="{{ $salesUrl }}#history" data-pos-nav="history">@svg('heroicon-o-clock')<span>{{ __('pos.workspace.history') }}</span></a>
        <a href="{{ $salesUrl }}#sync" data-pos-nav="sync">@svg('heroicon-o-arrow-path')<span>{{ __('pos.workspace.sync') }}</span></a>
    @else
        <button type="button" data-pos-nav="history">@svg('heroicon-o-clock')<span>{{ __('pos.workspace.history') }}</span></button>
        <button type="button" data-pos-nav="sync">@svg('heroicon-o-arrow-path')<span>{{ __('pos.workspace.sync') }}</span></button>
    @endif
</dialog>
