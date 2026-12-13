<x-filament-panels::page>
    @php
        if (! isset($branding['pos'], $branding['business'], $branding['receipt'], $branding['logo_url'])) {
            $appearance = app(\App\Services\AppearanceSettings::class);
            $branding = [
                ...$appearance->get(),
                'logo_url' => $appearance->logoUrl(),
                'receipt_logo_url' => $appearance->receiptLogoUrl(),
                'business' => $appearance->group('business'),
                'receipt' => $appearance->group('receipt'),
                'pos' => $appearance->group('pos'),
            ];
        }
    @endphp
    @php($currentSession = $this->currentSession)
    <div
        class="fox-pos-terminal"
        data-pos-terminal
        data-pos-presentation="{{ json_encode([
            'business' => $branding['business'],
            'receipt' => $branding['receipt'],
            'receipt_logo_url' => $branding['receipt']['show_logo'] ? $branding['receipt_logo_url'] : null,
            'branch' => [
                'name' => $currentSession?->location?->name,
                'address' => $currentSession?->location?->address,
                'phone' => $currentSession?->location?->phone,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}"
        data-pos-card-size="{{ $branding['pos']['product_card_size'] }}"
        data-pos-image-size="{{ $branding['pos']['product_image_size'] }}"
        data-pos-grid-density="{{ $branding['pos']['grid_density'] }}"
        data-pos-cart-density="{{ $branding['pos']['cart_density'] }}"
        data-pos-show-images="{{ (int) $branding['pos']['show_product_images'] }}"
        data-pos-show-sku="{{ (int) $branding['pos']['show_sku'] }}"
        data-pos-show-brand="{{ (int) $branding['pos']['show_brand'] }}"
        data-pos-show-stock="{{ (int) $branding['pos']['show_stock'] }}"
        data-pos-show-variants="{{ (int) $branding['pos']['show_variant_details'] }}"
        data-pos-boot-state="loading"
        data-pos-boot-failure="{{ __('pos.boot.failed') }}"
        wire:ignore.self
        dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}"
        lang="{{ app()->getLocale() }}"
        x-data
        x-load-css="[@js(\Illuminate\Support\Facades\Vite::asset('resources/css/filament/admin/pos-terminal.css'))]"
        x-init="$nextTick(() => document.dispatchEvent(new CustomEvent('pos-terminal:client-ready', { detail: { root: $el } })))"
        x-on:pos-print-receipt.window="$el.querySelector('.fox-pos-receipt:not([hidden]) [data-pos-print-receipt]')?.click()"
        x-on:keydown.f12.window.prevent="navigator.onLine && !$el.querySelector('[data-pos-online]').hidden && $wire.openCheckout()"
    >
        <div data-pos-loading-overlay role="status" aria-live="polite" aria-label="{{ __('pos.boot.loading') }}">
            <div data-pos-loading-card>
                <svg data-pos-loading-logo viewBox="0 0 260 72" role="img" aria-label="Fox &amp; Hema POS">
                    <g fill="#13b8a6" transform="translate(3 4)">
                        <path d="M7 9c18 3 29 12 29 30C18 35 8 25 7 9Z"/>
                        <path d="M36 30C37 11 51 4 65 2c-1 18-11 27-29 28Z"/>
                        <path d="M21 62c0-20 16-36 43-38-3 21-19 36-43 38Z"/>
                    </g>
                    <text x="81" y="32" fill="#fff" font-family="Segoe UI,Arial,sans-serif" font-size="23" font-weight="700">Fox &amp; Hema</text>
                    <text x="82" y="54" fill="#c5d2e5" font-family="Segoe UI,Arial,sans-serif" font-size="14" letter-spacing="3">POS</text>
                </svg>
                <span data-pos-loading-spinner aria-hidden="true"></span>
                <p data-pos-loading-message>{{ __('pos.boot.loading') }}</p>
                <button data-pos-loading-retry type="button" hidden onclick="window.location.reload()">{{ __('pos.boot.retry') }}</button>
            </div>
        </div>
        @php($offlineContext = app(\App\Http\Middleware\BindPosOfflineContext::class)->bind(request(), $this->offlineScope))
        @include('pos.terminal-header', [
            'branding' => $branding,
            'presentation' => [
                'branch_name' => $currentSession?->location?->name ?? $this->branchName ?? '—',
                'cashier_name' => auth()->user()?->name ?? '—',
                'device_code' => $currentSession?->posDevice?->device_code ?? '—',
                'shift_code' => $currentSession?->display_code ?? __('pos.status.no_open_shift'),
                'opened_at' => $currentSession?->opened_at?->format('Y-m-d H:i') ?? '—',
                'status' => $currentSession?->status ? __('pos.status.'.$currentSession->status) : __('pos.status.no_open_shift'),
                'opening_cash' => $currentSession?->opening_cash !== null
                    ? \App\Models\MoneyFormatter::amount($currentSession->opening_cash).' '.__('pos.currency')
                    : '—',
            ],
            'canViewShifts' => \App\Modules\POS\Filament\Resources\PosSessions\PosSessionResource::canViewAny(),
            'administrationUrl' => $this->administrationUrl,
            'initiallyOffline' => false,
        ])
        @include('pos.shell-status')
        <p class="fox-pos-stock-request-offline-notice" data-pos-stock-request-offline>
            {{ __('pos.stock_requests.offline_notice') }}
        </p>
        @include('pos.terminal-navigation', [
            'navigationEnabled' => $this->offlineScope !== null,
            {{-- Keep the normal page link in the server-rendered shell. The offline
                 client intercepts it and opens the local returns drawer when needed. --}}
            'returnsOffline' => false,
            'cashRefundAction' => $this->posCashRefundAction,
            'cashInAction' => $this->cashInAction,
            'cashOutAction' => $this->cashOutAction,
        ])
        @if ($this->offlineScope !== null)
            <section
                class="fox-pos-local-terminal"
                data-pos-local
                data-pos-context="{{ $offlineContext }}"
                wire:ignore
                data-pos-device-code="{{ $currentSession?->posDevice?->device_code }}"
                data-pos-scope="{{ json_encode($this->offlineScope, JSON_THROW_ON_ERROR) }}"
                data-pos-local-labels="{{ json_encode(__('pos.offline'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}"
                data-pos-csrf="{{ csrf_token() }}"
                data-pos-sync-url="{{ route('pos.offline.sync', ['device' => $this->offlineScope['device_id']]) }}"
                data-pos-outbox-url="{{ route('pos.offline.outbox', ['device' => $this->offlineScope['device_id']]) }}"
                data-pos-return-sync-url="{{ route('pos.offline.return-sync', ['device' => $this->offlineScope['device_id']]) }}"
                aria-label="{{ __('pos.offline.title') }}"
                hidden
            ></section>
        @endif
        @island(name: 'receipt', always: true)
        @if ($this->receipt)
            @php($receiptSettings = $branding['receipt'])
            @php($businessSettings = $branding['business'])
            @php($localizedReceiptSuffix = app()->isLocale('ar') ? 'ar' : 'en')
            <div
                class="fox-pos-receipt-launcher"
                wire:key="receipt-panel-{{ $this->receiptUuid }}"
                x-data="{ receiptOpen: true }"
                x-init="$nextTick(() => $refs.receiptDialog.showModal())"
            >
                <button
                    class="fox-pos-button fox-pos-button--primary fox-pos-receipt-reopen"
                    type="button"
                    x-show="!receiptOpen"
                    x-cloak
                    x-on:click="$refs.receiptDialog.showModal(); receiptOpen = true"
                    aria-haspopup="dialog"
                    aria-controls="pos-receipt-drawer"
                >
                    @svg('heroicon-o-receipt-percent')
                    {{ __('pos.receipt.view_receipt') }}
                </button>
                <dialog
                    id="pos-receipt-drawer"
                    class="fox-pos-drawer fox-pos-receipt-drawer"
                    x-ref="receiptDialog"
                    wire:ignore.self
                    x-on:close="receiptOpen = false; if (navigator.onLine) $wire.closeCompletedReceipt()"
                    x-on:click="if ($event.target === $el) $el.close()"
                    aria-labelledby="pos-receipt-panel-heading"
                >
                    <header class="fox-pos-drawer-heading">
                        <h2 id="pos-receipt-panel-heading">{{ __('pos.receipt.sale_complete') }}</h2>
                        <button class="fox-pos-drawer-close" type="button" x-on:click="$refs.receiptDialog.close()" aria-label="{{ __('pos.actions.close') }}">
                            @svg('heroicon-o-x-mark')
                        </button>
                    </header>
                    <section class="fox-pos-receipt" aria-labelledby="pos-receipt-heading"
                        data-paper-width="{{ $receiptSettings['paper_width'] }}"
                        data-receipt-spacing="{{ $receiptSettings['spacing'] }}"
                        style="--receipt-font-size: {{ $receiptSettings['font_size'] }}px; --receipt-logo-size: {{ $receiptSettings['logo_size'] }}mm; --receipt-header-align: {{ $receiptSettings['header_alignment'] }}; --receipt-footer-align: {{ $receiptSettings['footer_alignment'] }}; --receipt-separator: {{ $receiptSettings['separator'] }};">
                        <div class="fox-pos-receipt-actions">
                            <label class="fox-pos-receipt-paper">
                                <span>{{ __('pos.offline.paperSize') }}</span>
                                <select x-on:change="$el.closest('.fox-pos-receipt').dataset.paperWidth = $event.target.value">
                                    <option value="58mm" @selected($receiptSettings['paper_width'] === '58mm')>58 mm</option>
                                    <option value="80mm" @selected($receiptSettings['paper_width'] === '80mm')>80 mm</option>
                                </select>
                            </label>
                            <button class="fox-pos-button fox-pos-button--primary" type="button" data-pos-print-receipt>
                                @svg('heroicon-o-printer')
                                {{ __('pos.actions.print_receipt') }}
                            </button>
                            <button class="fox-pos-button" type="button" wire:click="startNewSale">
                                {{ __('pos.actions.new_sale') }}
                            </button>
                        </div>
                        <header class="fox-pos-receipt-header">
                            @if ($receiptSettings['show_logo'])
                                <img src="{{ $branding['receipt_logo_url'] }}" alt="{{ $businessSettings['name'] }}" class="fox-pos-receipt-logo" x-on:error="$el.remove()">
                            @endif
                            <div class="fox-pos-receipt-branch">
                                <h2 id="pos-receipt-heading">{{ __('pos.receipt.title') }}</h2>
                                @if ($receiptSettings['show_business_name'])
                                    <strong>{{ $businessSettings['name'] }}</strong>
                                @endif
                                @if ($receiptSettings['show_branch_name'])
                                    <strong>{{ $this->receipt['branch'] }}</strong>
                                @endif
                                @if ($receiptSettings['show_business_address'] && filled($businessSettings['address']))
                                    <span>{{ $businessSettings['address'] }}</span>
                                @endif
                                @if ($receiptSettings['show_branch_address'] && filled($this->receipt['branch_address']))
                                    <span>{{ $this->receipt['branch_address'] }}</span>
                                @endif
                                @if ($receiptSettings['show_business_phone'] && filled($businessSettings['phone']))
                                    <span dir="ltr">{{ $businessSettings['phone'] }}</span>
                                @endif
                                @if ($receiptSettings['show_branch_phone'] && filled($this->receipt['branch_phone']))
                                    <span dir="ltr">{{ $this->receipt['branch_phone'] }}</span>
                                @endif
                                @foreach ([
                                    'secondary_phone' => 'show_secondary_phone',
                                    'whatsapp' => 'show_whatsapp',
                                    'email' => 'show_email',
                                    'website' => 'show_website',
                                    'commercial_number' => 'show_commercial_number',
                                    'tax_number' => 'show_tax_number',
                                ] as $businessField => $visibilityField)
                                    @if ($receiptSettings[$visibilityField] && filled($businessSettings[$businessField]))
                                        <span>{{ $businessSettings[$businessField] }}</span>
                                    @endif
                                @endforeach
                            </div>
                            <div class="fox-pos-receipt-meta">
                                <div class="fox-pos-receipt-invoice">
                                    <span>{{ __('pos.receipt.invoice') }}</span>
                                    <strong><bdi>{{ $this->receipt['invoice_number'] }}</bdi></strong>
                                    @php($invoiceBarcode = app(\App\Modules\Products\Services\VariantBarcode::class)->svg($this->receipt['invoice_number']))
                                    @if ($invoiceBarcode)
                                        <div class="fox-pos-invoice-barcode" dir="ltr">{!! $invoiceBarcode !!}</div>
                                    @endif
                                </div>
                                <div><span>{{ __('pos.receipt.date') }}</span><strong><bdi>{{ $this->receipt['date'] }}</bdi></strong></div>
                                @if ($receiptSettings['show_cashier'])
                                    <div><span>{{ __('pos.receipt.cashier') }}</span><strong>{{ $this->receipt['cashier'] }}</strong></div>
                                @endif
                                @if (filled($this->receipt['customer_name']))
                                    <div><span>{{ __('pos.payment.customer') }}</span><strong>{{ $this->receipt['customer_name'] }}</strong></div>
                                @endif
                            </div>
                        </header>

                        <div class="fox-pos-receipt-lines">
                            <div class="fox-pos-receipt-items-heading">
                                <span>{{ __('pos.receipt.item') }}</span>
                                <span>{{ __('pos.receipt.amount') }}</span>
                            </div>
                            @foreach ($this->receipt['items'] as $item)
                                <article class="fox-pos-receipt-line">
                                    <div class="fox-pos-receipt-item">
                                        <strong>{{ $item['name'] }}</strong>
                                        <small>
                                            @if ($receiptSettings['show_sku'] && $item['sku'])
                                                <bdi>{{ $item['sku'] }}</bdi>
                                            @endif
                                            @if ($receiptSettings['show_brand'] && filled($item['brand']))
                                                · {{ $item['brand'] }}
                                            @endif
                                            @if ($receiptSettings['show_variant'] && filled($item['variant']))
                                                · {{ $item['variant'] }}
                                            @endif
                                            @if ($receiptSettings['show_size'] && $item['size'])
                                                · {{ __('pos.fields.size') }}: {{ $item['size'] }}
                                            @endif
                                            @if ($receiptSettings['show_color'] && $item['color'])
                                                · {{ __('pos.fields.color') }}: {{ $item['color'] }}
                                            @endif
                                        </small>
                                        <span class="fox-pos-receipt-item-calculation">
                                            <bdi>{{ \Brick\Math\BigDecimal::of($item['quantity'])->strippedOfTrailingZeros() }}</bdi>
                                            ×
                                            <bdi>{{ \App\Models\MoneyFormatter::amount($item['unit_price']) }}</bdi>
                                        </span>
                                        @if ((float) $item['line_discount'] > 0)
                                            <small>{{ __('pos.receipt.line_discount') }}: <bdi>{{ \App\Models\MoneyFormatter::amount($item['line_discount']) }}</bdi></small>
                                        @endif
                                        @if ((float) $item['order_discount'] > 0)
                                            <small>{{ __('pos.receipt.order_discount') }}: <bdi>{{ \App\Models\MoneyFormatter::amount($item['order_discount']) }}</bdi></small>
                                        @endif
                                    </div>
                                    <strong class="fox-pos-receipt-item-total"><bdi>{{ \App\Models\MoneyFormatter::amount($item['total']) }}</bdi></strong>
                                </article>
                            @endforeach
                        </div>

                        <dialog class="fox-pos-mobile-filter-sheet" data-pos-stock-filter-sheet aria-labelledby="pos-mobile-filter-heading">
                            <header>
                                <h2 id="pos-mobile-filter-heading">{{ __('pos.stock_explorer.filters.title') }}</h2>
                                <button type="button" data-pos-close-stock-filters aria-label="{{ __('pos.actions.close') }}">@svg('heroicon-o-x-mark')</button>
                            </header>
                            <div class="fox-pos-mobile-filter-controls">
                                <label><span>{{ __('pos.stock_explorer.filters.brand') }}</span><select wire:model.live="stockExplorerBrandId"><option value="">{{ __('pos.stock_explorer.filters.all_brands') }}</option>@foreach ($this->stockExplorerFilterOptions['brands'] as $brand)<option value="{{ $brand['id'] }}">{{ $brand['name'] }}</option>@endforeach</select></label>
                                <label><span>{{ __('pos.stock_explorer.filters.category') }}</span><select wire:model.live="stockExplorerCategoryId"><option value="">{{ __('pos.stock_explorer.filters.all_categories') }}</option>@foreach ($this->stockExplorerFilterOptions['categories'] as $category)<option value="{{ $category['id'] }}">{{ $category['name'] }}</option>@endforeach</select></label>
                                <label><span>{{ __('pos.fields.size') }}</span><select wire:model.live="stockExplorerSizeId"><option value="">{{ __('pos.stock_explorer.filters.all_sizes') }}</option>@foreach ($this->stockExplorerFilterOptions['sizes'] as $size)<option value="{{ $size['id'] }}">{{ $size['name'] }}</option>@endforeach</select></label>
                                <label><span>{{ __('pos.fields.color') }}</span><select wire:model.live="stockExplorerColorId"><option value="">{{ __('pos.stock_explorer.filters.all_colors') }}</option>@foreach ($this->stockExplorerFilterOptions['colors'] as $color)<option value="{{ $color['id'] }}">{{ $color['name'] }}</option>@endforeach</select></label>
                                <label><span>{{ __('pos.stock_explorer.locations') }}</span><select wire:model.live="stockExplorerLocationId"><option value="">{{ __('pos.stock_explorer.locations') }}</option>@foreach ($this->stockExplorerLocations as $location)<option value="{{ $location['id'] }}">{{ $location['name'] }}</option>@endforeach</select></label>
                                <label class="fox-pos-stock-explorer-check"><input type="checkbox" wire:model.live="stockExplorerAvailableOnly"> {{ __('pos.stock_explorer.filters.available_only') }}</label>
                                <label class="fox-pos-stock-explorer-check"><input type="checkbox" wire:model.live="stockExplorerOutOfStock"> {{ __('pos.stock_explorer.filters.out_of_stock') }}</label>
                            </div>
                            <footer>
                                <button type="button" class="fox-pos-button" wire:click="clearStockExplorerFilters">{{ __('pos.stock_explorer.filters.clear') }}</button>
                                <button type="button" class="fox-pos-button fox-pos-button--primary" data-pos-close-stock-filters>{{ __('pos.stock_explorer.filters.apply') }}</button>
                            </footer>
                        </dialog>

                        <dl class="fox-pos-receipt-totals">
                            @if ($receiptSettings['show_quantity_total'])
                                <div><dt>{{ __('pos.receipt.quantity_total') }}</dt><dd><bdi>{{ \Brick\Math\BigDecimal::of($this->receipt['quantity_total'])->strippedOfTrailingZeros() }}</bdi></dd></div>
                            @endif
                            <div><dt>{{ __('pos.cart.subtotal') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['subtotal']) }} {{ __('pos.currency') }}</bdi></dd></div>
                            <div><dt>{{ __('pos.cart.discount') }}</dt><dd>− <bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['product_discount_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                            @if ((float) $this->receipt['manual_discount_amount'] > 0)
                                <div><dt>{{ __('pos.cart.manual_discount') }}</dt><dd>− <bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['manual_discount_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                            @endif
                            <div><dt>{{ __('pos.cart.tax') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['tax_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                            <div><dt>{{ __('pos.cart.net_total') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['total_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                            @if ((float) $this->receipt['surcharge_amount'] > 0)
                                <div><dt>{{ __('pos.payment.surcharge') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['surcharge_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                            @endif
                            <div class="fox-pos-receipt-total"><dt>{{ __('pos.payment.final_payable') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['payable_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                            <div><dt>{{ __('pos.receipt.paid_amount') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['paid_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                        </dl>

                        <section class="fox-pos-receipt-payment-section" aria-label="{{ __('pos.receipt.payment_breakdown') }}">
                            <h3>{{ __('pos.receipt.payment_breakdown') }}</h3>
                            <div class="fox-pos-receipt-payments">
                                @foreach ($this->receipt['payments'] as $payment)
                                    <div class="fox-pos-receipt-line">
                                        <div class="fox-pos-receipt-payment-method">
                                            <strong>{{ $payment['method'] }}</strong>
                                            @if (filled($payment['reference']))
                                                <small>{{ __('pos.payment.reference') }}: <bdi>{{ $payment['reference'] }}</bdi></small>
                                            @endif
                                        </div>
                                        <strong class="fox-pos-receipt-item-total"><bdi>{{ \App\Models\MoneyFormatter::amount($payment['base_amount']) }} + {{ \App\Models\MoneyFormatter::amount($payment['surcharge_amount']) }} {{ __('pos.currency') }}</bdi></strong>
                                    </div>
                                @endforeach
                                @if ($this->receipt['cash_used'])
                                    <dl class="fox-pos-receipt-change">
                                        <dt>{{ __('pos.payment.cash_received') }}</dt>
                                        <dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['cash_received']) }} {{ __('pos.currency') }}</bdi></dd>
                                    </dl>
                                    <dl class="fox-pos-receipt-change">
                                        <dt>{{ __('pos.receipt.change') }}</dt>
                                        <dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->receipt['change']) }} {{ __('pos.currency') }}</bdi></dd>
                                    </dl>
                                @endif
                            </div>
                        </section>
                        <p class="fox-pos-receipt-thanks">{{ $receiptSettings['thank_you_'.$localizedReceiptSuffix] ?: __('pos.receipt.thank_you') }}</p>
                        @if (filled($receiptSettings['return_policy_'.$localizedReceiptSuffix]))
                            <p class="fox-pos-receipt-policy">{{ $receiptSettings['return_policy_'.$localizedReceiptSuffix] }}</p>
                        @endif
                        @if (filled($receiptSettings['footer_text_'.$localizedReceiptSuffix]))
                            <p class="fox-pos-receipt-footer">{{ $receiptSettings['footer_text_'.$localizedReceiptSuffix] }}</p>
                        @endif
                    </section>
                </dialog>
            </div>
        @endif
        @endisland

        @island(name: 'cart-errors', always: true)
        <div data-pos-errors @if (! $errors->any()) hidden @endif>
            @if ($errors->any())
                <div class="fox-pos-errors" role="alert">
                    <strong>{{ __('pos.validation.review_errors') }}</strong>
                    <ul>
                        @foreach ($errors->all() as $error)
                            <li>{{ preg_match('/[0-9a-f]{8}-[0-9a-f-]{27,}|SQLSTATE|Exception|\b\w+_id\b|idempotency/i', $error) ? __('pos.offline.syncErrorHelp') : $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
        @endisland

        <div data-pos-online>
        @if (! $this->currentSession)
            <div class="fox-pos-empty-shift" role="status">
                <div>
                    <strong>{{ __('pos.status.shift_required') }}</strong>
                    <span>{{ __('pos.status.shift_required_hint') }}</span>
                </div>
                <a class="fox-pos-button fox-pos-button--primary" href="{{ route('filament.admin.resources.pos-sessions.index') }}">
                    @svg('heroicon-o-play')
                    {{ __('pos.actions.open_shift') }}
                </a>
            </div>
        @endif



        @if (! $this->showStockExplorer)
        <div class="fox-pos-workspace" data-pos-sales-workspace>
            <aside class="fox-pos-cart" aria-labelledby="pos-cart-heading">
                @island(name: 'cart', always: true)
                <div class="fox-pos-cart-sale">
                    @if ($this->cartQuote['items'] !== [])
                        <button type="button" class="fox-pos-mobile-cart-shortcut" x-data="{ cartVisible: false }" x-init="new IntersectionObserver(([entry]) => cartVisible = entry.isIntersecting, { threshold: 0.1 }).observe($el.closest('.fox-pos-cart'))" x-show="!cartVisible" x-on:click="$el.closest('.fox-pos-cart').scrollIntoView({ behavior: 'smooth', block: 'start' })">
                            {{ __('pos.cart.title') }} · {{ collect($this->cartQuote['items'])->sum(fn (array $item): int => (int) $item['quantity']) }} · {{ \App\Models\MoneyFormatter::amount($this->cartQuote['total_amount']) }} {{ __('pos.currency') }}
                        </button>
                    @endif
                    <div class="fox-pos-section-heading">
                        <h2 id="pos-cart-heading">@svg('heroicon-o-shopping-cart') {{ __('pos.cart.title') }} <span>({{ count($this->cartQuote['items']) }})</span></h2>
                        <button class="fox-pos-clear" type="button" wire:click="clearCart" @disabled($this->cart === [])>
                            @svg('heroicon-o-trash')
                            {{ __('pos.actions.clear_cart') }}
                        </button>
                    </div>

                    @if ($this->cartQuote['items'] === [])
                        <div class="fox-pos-cart-empty">
                            @svg('heroicon-o-shopping-bag')
                            <span>{{ __('pos.cart.empty') }}</span>
                        </div>
                    @else
                        <div class="fox-pos-cart-items">
                            @foreach ($this->cartQuote['items'] as $item)
                                <article class="fox-pos-cart-item" wire:key="pos-cart-item-{{ $item['variant_id'] }}">
                                    <img src="{{ $item['image'] ?: asset('images/product-placeholder.svg') }}" alt="" loading="lazy">
                                    <div class="fox-pos-cart-item-body">
                                        <strong>{{ $item['product_name'] }}</strong>
                                        <small>{{ $item['variant_name'] }}</small>
                                        <div class="fox-pos-cart-variant-details">
                                            @if (filled($item['sku']))
                                                <small><bdi>{{ __('invoices.sku') }}: {{ $item['sku'] }}</bdi></small>
                                            @endif
                                            @if (filled($item['barcode']))
                                                <small><bdi>{{ __('pos.history.barcode') }}: {{ $item['barcode'] }}</bdi></small>
                                            @endif
                                            @if (filled($item['size']))
                                                <small>{{ __('pos.fields.size') }}: {{ $item['size'] }}</small>
                                            @endif
                                            @if (filled($item['color']))
                                                <small>{{ __('pos.fields.color') }}: {{ $item['color'] }}</small>
                                            @endif
                                        </div>
                                        <small class="fox-pos-unit-price">{{ __('pos.ui.unit_price') }} <bdi>{{ \App\Models\MoneyFormatter::amount($item['unit_price']) }} {{ __('pos.currency') }}</bdi></small>
                                        @if ($item['discounts'] !== [])
                                            <label class="fox-pos-cart-discount">
                                                <span>{{ __('pos.cart.discount') }}</span>
                                                <select
                                                    aria-label="{{ __('pos.cart.discount') }}"
                                                    wire:change="setDiscount({{ $item['variant_id'] }}, $event.target.value)"
                                                >
                                                    <option value="" @selected($item['discount_id'] === null)>{{ __('pos.cart.no_discount') }}</option>
                                                    @foreach ($item['discounts'] as $discount)
                                                        <option value="{{ $discount['id'] }}" @selected($item['discount_id'] === $discount['id'])>
                                                            {{ $discount['name'] }} ({{ rtrim(rtrim($discount['value'], '0'), '.') }}%)
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </label>
                                        @endif
                                        <div class="fox-pos-cart-line-breakdown">
                                            @if (! \Brick\Math\BigDecimal::of($item['discount_amount'])->isZero())
                                                <small>{{ __('pos.cart.discount') }}: <bdi>{{ \App\Models\MoneyFormatter::amount($item['discount_amount']) }} {{ __('pos.currency') }}</bdi></small>
                                            @endif
                                            @if (! \Brick\Math\BigDecimal::of($item['tax_amount'])->isZero())
                                                <small>{{ __('invoices.tax') }}: <bdi>{{ \App\Models\MoneyFormatter::amount($item['tax_amount']) }} {{ __('pos.currency') }}</bdi></small>
                                            @endif
                                        </div>
                                        <div class="fox-pos-cart-controls">
                                            <span class="fox-pos-cart-line-total"><bdi>{{ \App\Models\MoneyFormatter::amount($item['line_total']) }} {{ __('pos.currency') }}</bdi></span>
                                            <div class="fox-pos-quantity">
                                                <button type="button" aria-label="{{ __('pos.actions.decrease_quantity') }}" wire:click="changeQuantity({{ $item['variant_id'] }}, -1)" @disabled((float) $item['quantity'] <= 1)>−</button>
                                                <input
                                                    type="number"
                                                    min="1"
                                                    step="1"
                                                    inputmode="numeric"
                                                    aria-label="{{ __('invoices.quantity') }}"
                                                    value="{{ \Brick\Math\BigDecimal::of($item['quantity'])->strippedOfTrailingZeros() }}"
                                                    wire:change="setQuantity({{ $item['variant_id'] }}, $event.target.value)"
                                                >
                                                <button type="button" aria-label="{{ __('pos.actions.increase_quantity') }}" wire:click="changeQuantity({{ $item['variant_id'] }}, 1)">+</button>
                                            </div>
                                        </div>
                                    </div>
                                    <button class="fox-pos-remove" type="button" aria-label="{{ __('pos.actions.remove') }}" wire:click="removeFromCart({{ $item['variant_id'] }})">
                                        @svg('heroicon-o-x-mark')
                                    </button>
                                </article>
                            @endforeach
                        </div>
                    @endif

                    <div class="fox-pos-cart-footer">
                    <dl class="fox-pos-totals">
                        <div><dt>{{ __('pos.cart.subtotal') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->cartQuote['subtotal']) }} {{ __('pos.currency') }}</bdi></dd></div>
                        <div class="fox-pos-discount-total"><dt>{{ __('pos.cart.discount') }}</dt><dd><bdi>− {{ \App\Models\MoneyFormatter::amount($this->cartQuote['discount_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                        <div><dt>{{ __('pos.cart.tax') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->cartQuote['tax_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                        <div class="fox-pos-total"><dt>{{ __('pos.cart.total') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::amount($this->cartQuote['total_amount']) }} {{ __('pos.currency') }}</bdi></dd></div>
                    </dl>
                    <section class="fox-pos-manual-discount-panel" aria-label="{{ __('pos.cart.manual_discount_type') }}">
                        <div class="fox-pos-manual-discount-heading">
                            <span aria-hidden="true">@svg('heroicon-o-tag')</span>
                            <div>
                                <strong>{{ __('pos.cart.manual_discount_type') }}</strong>
                                <small>{{ $this->manualDiscountType === 'fixed'
                                    ? __('pos.discount_types.fixed')
                                    : ($this->manualDiscountType === 'percentage'
                                        ? __('pos.discount_types.percentage')
                                        : __('pos.cart.no_manual_discount')) }}</small>
                            </div>
                        </div>
                        <div class="fox-pos-manual-discount-options" role="group" aria-label="{{ __('pos.cart.manual_discount_type') }}">
                            <button
                                type="button"
                                @class(['is-selected' => $this->manualDiscountType === null])
                                aria-pressed="{{ $this->manualDiscountType === null ? 'true' : 'false' }}"
                                wire:click="$set('manualDiscountType', null)"
                            >{{ __('pos.cart.no_manual_discount') }}</button>
                            <button
                                type="button"
                                @class(['is-selected' => $this->manualDiscountType === 'fixed'])
                                aria-pressed="{{ $this->manualDiscountType === 'fixed' ? 'true' : 'false' }}"
                                wire:click="$set('manualDiscountType', 'fixed')"
                            >{{ __('pos.discount_types.fixed') }}</button>
                            <button
                                type="button"
                                @class(['is-selected' => $this->manualDiscountType === 'percentage'])
                                aria-pressed="{{ $this->manualDiscountType === 'percentage' ? 'true' : 'false' }}"
                                wire:click="$set('manualDiscountType', 'percentage')"
                            >{{ __('pos.discount_types.percentage') }}</button>
                        </div>
                        @if ($this->manualDiscountType !== null)
                            <label class="fox-pos-manual-discount-value">
                                <span>{{ __('pos.cart.manual_discount_value') }}</span>
                                <input type="number" min="0" step="0.01" wire:model.blur="manualDiscountValue">
                            </label>
                        @endif
                    </section>

                    <button
                        class="fox-pos-checkout-button"
                        type="button"
                        x-on:click="$wire.openCheckout()"
                        @disabled(! $this->currentSession || $this->cartQuote['items'] === [] || ! app(\App\Modules\POS\Services\PosAccess::class)->can(auth()->user(), \App\Modules\POS\Services\PosPermissions::CHECKOUT))
                        wire:loading.attr="disabled"
                        wire:target="checkout,openCheckout"
                    >
                        <span>@svg('heroicon-o-credit-card') {{ __('pos.actions.checkout') }}</span>
                        <kbd>F12</kbd>
                    </button>
                    </div>
                </div>
                @endisland

                <dialog class="fox-pos-drawer" data-pos-online-history-dialog aria-labelledby="pos-online-history-heading">
                    <header class="fox-pos-drawer-heading">
                        <h2 id="pos-online-history-heading">{{ __('pos.workspace.history') }}</h2>
                        <button class="fox-pos-drawer-close" type="button" data-pos-dialog-close aria-label="{{ __('pos.actions.close') }}">@svg('heroicon-o-x-mark')</button>
                    </header>
                <div class="fox-pos-history-content" data-pos-online-history-content>
                @if ($this->recentTransactions !== [])
                    <section class="fox-pos-recent">
                        <h3>{{ __('pos.receipt.recent') }}</h3>
                        @foreach ($this->recentTransactions as $transaction)
                            <article class="fox-pos-recent-sale grid gap-3 rounded-xl border border-slate-200 bg-white p-3 text-slate-800 shadow-sm dark:border-[var(--fox-border)] dark:bg-[var(--fox-surface)] dark:text-[var(--fox-ink)]" wire:key="pos-history-{{ $transaction['uuid'] }}">
                                <button
                                    class="fox-pos-history-card flex w-full items-center justify-between gap-3 rounded-lg border px-3 py-2 text-start"
                                    type="button"
                                    wire:click="openReceipt('{{ $transaction['uuid'] }}')"
                                >
                                    <span class="min-w-0">
                                        <span class="block text-xs font-medium text-slate-500 dark:text-[var(--fox-muted)]">{{ __('invoices.invoice_number') }}</span>
                                        <strong class="fox-pos-history-accent block truncate text-sm font-bold"><bdi>{{ $transaction['invoice_number'] }}</bdi></strong>
                                    </span>
                                    <span class="shrink-0 rounded-full px-2 py-1 text-xs font-semibold {{ $transaction['status'] === 'posted' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200' : ($transaction['status'] === 'cancelled' ? 'bg-rose-100 text-rose-800 dark:bg-rose-900/50 dark:text-rose-200' : 'bg-slate-100 text-slate-700 dark:bg-slate-700 dark:text-slate-200') }}">
                                        {{ $transaction['status_label'] }}
                                    </span>
                                </button>

                                <div class="grid grid-cols-1 gap-x-3 gap-y-1 text-xs text-slate-600 dark:text-[var(--fox-muted)] sm:grid-cols-2">
                                    <span><strong class="text-slate-700 dark:text-[var(--fox-ink)]">{{ __('pos.history.transaction_at') }}:</strong> <bdi>{{ $transaction['date_time'] ?? '—' }}</bdi></span>
                                    <span><strong class="text-slate-700 dark:text-[var(--fox-ink)]">{{ __('pos.receipt.cashier') }}:</strong> <bdi>{{ $transaction['cashier'] ?? '—' }}</bdi></span>
                                    @if (filled($transaction['customer_name']))
                                        <span class="sm:col-span-2"><strong class="text-slate-700 dark:text-[var(--fox-ink)]">{{ __('invoices.customer') }}:</strong> <bdi>{{ $transaction['customer_name'] }}</bdi></span>
                                    @endif
                                </div>

                                <div class="grid gap-2">
                                    @foreach ($transaction['items'] as $item)
                                        <div class="grid gap-2 rounded-lg border border-slate-100 bg-white p-2 dark:border-[var(--fox-border)] dark:bg-[var(--fox-surface)]" wire:key="pos-history-{{ $transaction['uuid'] }}-item-{{ $loop->index }}">
                                            <div class="grid grid-cols-[2.5rem_minmax(0,1fr)] items-start gap-2">
                                                <img class="h-10 w-10 rounded-md bg-slate-100 object-cover dark:bg-[var(--fox-canvas)]" src="{{ $item['image'] }}" alt="{{ $item['product_name'] }}" width="40" height="40" loading="lazy">
                                                <div class="min-w-0">
                                                    <div class="flex flex-wrap items-baseline gap-x-2">
                                                        <strong class="text-sm font-semibold text-slate-900 dark:text-[var(--fox-ink)]">{{ $item['product_name'] }}</strong>
                                                        @if (filled($item['brand_name']))
                                                            <span class="text-xs text-slate-500 dark:text-[var(--fox-muted)]">{{ __('pos.catalog.brand') }}: <bdi>{{ $item['brand_name'] }}</bdi></span>
                                                        @endif
                                                    </div>
                                                    <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-slate-600 dark:text-[var(--fox-muted)]">
                                                        <span><strong>{{ __('pos.history.variant') }}:</strong> <bdi>{{ $item['variant_name'] }}</bdi></span>
                                                        @if (filled($item['color']))
                                                            <span class="inline-flex items-center gap-1">
                                                                <span class="h-3 w-3 rounded-full border border-slate-300 dark:border-[var(--fox-border)]" style="background-color: {{ $item['color_swatch'] ?? '#e2e8f0' }}"></span>
                                                                <span>{{ __('invoices.color') }}: <bdi>{{ $item['color'] }}</bdi></span>
                                                            </span>
                                                        @endif
                                                        @if (filled($item['size']))
                                                            <span>{{ __('invoices.size') }}: <bdi>{{ $item['size'] }}</bdi></span>
                                                        @endif
                                                        @if (filled($item['sku']))
                                                            <span><bdi>{{ __('invoices.sku') }}: {{ $item['sku'] }}</bdi></span>
                                                        @endif
                                                        @if (filled($item['barcode']))
                                                            <span><bdi>{{ __('pos.history.barcode') }}: {{ $item['barcode'] }}</bdi></span>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>

                                            <dl class="grid grid-cols-1 gap-x-3 gap-y-1 border-t border-slate-100 pt-2 text-xs dark:border-[var(--fox-border)] dark:text-[var(--fox-muted)] sm:grid-cols-2">
                                                <div class="flex justify-between gap-2"><dt>{{ __('invoices.quantity') }}</dt><dd class="font-medium"><bdi>{{ \App\Models\QuantityFormatter::format($item['quantity']) }}</bdi></dd></div>
                                                <div class="flex justify-between gap-2"><dt>{{ __('invoices.unit_price') }}</dt><dd class="font-medium"><bdi>{{ \App\Models\MoneyFormatter::precise($item['unit_price'], $transaction['currency']) }}</bdi></dd></div>
                                                <div class="flex justify-between gap-2"><dt>{{ __('invoices.line_discount') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($item['product_discount'], $transaction['currency']) }}</bdi></dd></div>
                                                <div class="flex justify-between gap-2"><dt>{{ __('invoices.order_discount') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($item['order_discount'], $transaction['currency']) }}</bdi></dd></div>
                                                <div class="flex justify-between gap-2"><dt>{{ __('invoices.tax') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($item['tax_amount'], $transaction['currency']) }}</bdi></dd></div>
                                                <div class="fox-pos-history-accent flex justify-between gap-2 font-semibold"><dt>{{ __('invoices.total') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($item['line_total'], $transaction['currency']) }}</bdi></dd></div>
                                            </dl>
                                        </div>
                                    @endforeach
                                </div>

                                <dl class="grid grid-cols-1 gap-x-3 gap-y-1 rounded-lg bg-slate-50 p-2 text-xs dark:bg-[var(--fox-canvas)] dark:text-[var(--fox-muted)] sm:grid-cols-2">
                                    <div class="flex justify-between gap-2"><dt>{{ __('invoices.quantity_total') }}</dt><dd><bdi>{{ \App\Models\QuantityFormatter::format($transaction['quantity_total']) }}</bdi></dd></div>
                                    <div class="flex justify-between gap-2"><dt>{{ __('invoices.subtotal') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($transaction['subtotal'], $transaction['currency']) }}</bdi></dd></div>
                                    <div class="flex justify-between gap-2"><dt>{{ __('invoices.discount') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($transaction['discount_amount'], $transaction['currency']) }}</bdi></dd></div>
                                    <div class="flex justify-between gap-2"><dt>{{ __('invoices.tax') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($transaction['tax_amount'], $transaction['currency']) }}</bdi></dd></div>
                                    <div class="flex justify-between gap-2"><dt>{{ __('invoices.payment_surcharge') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($transaction['surcharge_amount'], $transaction['currency']) }}</bdi></dd></div>
                                    <div class="fox-pos-history-accent flex justify-between gap-2 font-bold"><dt>{{ __('invoices.paid_amount') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($transaction['paid_amount'], $transaction['currency']) }}</bdi></dd></div>
                                </dl>

                                <div class="grid gap-1 text-xs">
                                    <strong class="text-slate-700 dark:text-[var(--fox-ink)]">{{ __('pos.history.payment_methods') }}</strong>
                                    <div class="flex flex-wrap gap-1.5">
                                        @forelse ($transaction['payment_methods'] as $payment)
                                            <span class="fox-pos-history-chip inline-flex items-center gap-1 rounded-full px-2 py-1">
                                                <span>{{ $payment['name'] ?? '—' }}</span>
                                                @if (filled($payment['amount']))
                                                    <bdi class="font-semibold">{{ \App\Models\MoneyFormatter::format($payment['amount'], $transaction['currency']) }}</bdi>
                                                @endif
                                            </span>
                                        @empty
                                            <span class="text-slate-500 dark:text-[var(--fox-muted)]">—</span>
                                        @endforelse
                                    </div>
                                </div>
                            </article>
                        @endforeach
                    </section>
                @else
                    <p class="fox-pos-drawer-empty">{{ __('pos.offline.noSalesHistory') }}</p>
                @endif
                </div>
                </dialog>
            </aside>

            @island(name: 'catalog', always: true)
            <main class="fox-pos-catalog" aria-label="{{ __('pos.catalog.title') }}" data-pos-pagination-scroll-target>
                <nav class="fox-pos-categories" aria-label="{{ __('pos.catalog.categories') }}">
                    <button class="{{ $this->categoryId === null ? 'is-selected' : '' }}" type="button" wire:click="$set('categoryId', null)">
                        @svg('heroicon-o-squares-2x2')
                        {{ __('pos.catalog.all_categories') }}
                    </button>
                    @foreach ($this->filters['categories'] as $category)
                        <button class="{{ $this->categoryId === $category['id'] ? 'is-selected' : '' }}" type="button" wire:click="$set('categoryId', {{ $category['id'] }})">
                            {{ $category['name'] }}
                        </button>
                    @endforeach
                </nav>

                <div class="fox-pos-catalog-toolbar">
                    <label class="fox-pos-search">
                        @svg('heroicon-o-magnifying-glass')
                        <input
                            type="search"
                            placeholder="{{ __('pos.catalog.search') }}"
                            aria-label="{{ __('pos.catalog.search') }}"
                            wire:model.live.debounce.300ms="search"
                        >
                        <span wire:loading wire:target="search" class="fox-pos-spinner"></span>
                    </label>
                    <label>
                        <span class="sr-only">{{ __('pos.catalog.brand') }}</span>
                        <select wire:model.live="brandId">
                            <option value="">{{ __('pos.catalog.all_brands') }}</option>
                            @foreach ($this->filters['brands'] as $brand)
                                <option value="{{ $brand['id'] }}">{{ $brand['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>
                        <span class="sr-only">{{ __('pos.fields.size') }}</span>
                        <select wire:model.live="sizeId">
                            <option value="">{{ __('pos.catalog.all_sizes') }}</option>
                            @foreach ($this->filters['sizes'] as $size)
                                <option value="{{ $size['id'] }}">{{ $size['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label>
                        <span class="sr-only">{{ __('pos.fields.color') }}</span>
                        <select wire:model.live="colorId">
                            <option value="">{{ __('pos.catalog.all_colors') }}</option>
                            @foreach ($this->filters['colors'] as $color)
                                <option value="{{ $color['id'] }}">{{ $color['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <span class="fox-pos-product-count">{{ __('pos.catalog.products_count', ['count' => $this->products['total']]) }}</span>
                </div>

                @if ($this->products['items'] === [])
                    <div class="fox-pos-no-products">
                        @svg('heroicon-o-magnifying-glass')
                        <strong>{{ __('pos.catalog.no_products') }}</strong>
                        <span>{{ __('pos.catalog.no_products_hint') }}</span>
                    </div>
                @else
                    <div class="fox-pos-product-grid" wire:loading.class="is-loading" wire:target="search,categoryId,brandId,sizeId,colorId,nextPage,previousPage">
                        @foreach ($this->products['items'] as $product)
                            @php
                                $selectedVariantId = (int) ($this->selectedVariantIds[$product['id']] ?? $product['variants'][0]['id']);
                                $selectedVariant = collect($product['variants'])->firstWhere('id', $selectedVariantId) ?? $product['variants'][0];
                                $canCheckoutPos = $this->currentSession !== null && app(\App\Modules\POS\Services\PosAccess::class)->can(auth()->user(), \App\Modules\POS\Services\PosPermissions::CHECKOUT);
                            @endphp
                            <article @class(['fox-pos-product-card', 'is-out-of-stock' => (float) $selectedVariant['available'] <= 0])>
                                @if (count($product['discounts']) === 1)
                                    <span class="fox-pos-product-badge">{{ __('pos.catalog.discount_badge', ['value' => rtrim(rtrim($product['discounts'][0]['value'], '0'), '.')]) }}</span>
                                @endif
                                <img class="fox-pos-product-image" src="{{ $selectedVariant['image'] ?: $product['image'] ?: asset('images/fox-hema-logo.svg') }}" alt="{{ $product['name'] }}" loading="lazy">
                                <h3 title="{{ $product['name'] }}"><bdi>{{ $product['name'] }}</bdi></h3>
                                <div class="fox-pos-product-meta">
                                    @if (filled($selectedVariant['sku'] ?? $product['sku'] ?? null))
                                        <span class="fox-pos-product-sku"><bdi>{{ $selectedVariant['sku'] ?? $product['sku'] }}</bdi></span>
                                    @endif
                                    @if (filled($product['brand'] ?? null))
                                        <span class="fox-pos-product-brand">{{ $product['brand'] }}</span>
                                    @endif
                                </div>
                                <div class="fox-pos-card-variants">
                                    @php
                                        $sizeGroups = collect($product['variants'])->filter(fn ($variant) => filled($variant['size']))->groupBy('size');
                                        $colorGroups = collect($product['variants'])->filter(fn ($variant) => filled($variant['color']))->groupBy('color');
                                    @endphp
                                    @if ($sizeGroups->isNotEmpty())
                                        <div class="fox-pos-card-variant-group" role="group" aria-label="{{ __('pos.fields.size') }}">
                                            <span class="fox-pos-card-variant-label">{{ __('pos.fields.size') }}</span>
                                            <div class="fox-pos-card-sizes">
                                                @foreach ($sizeGroups as $sizeName => $sizeVariants)
                                                    @php
                                                        $sizeVariant = $sizeVariants->firstWhere('color', $selectedVariant['color']) ?? $sizeVariants->first();
                                                    @endphp
                                                    <button type="button" @class(['is-selected' => $selectedVariant['size'] === $sizeVariant['size']])
                                                        aria-pressed="{{ $selectedVariant['size'] === $sizeVariant['size'] ? 'true' : 'false' }}"
                                                        wire:click="selectVariant({{ $product['id'] }}, {{ $sizeVariant['id'] }})">{{ $sizeName }}</button>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endif
                                    @if ($colorGroups->isNotEmpty())
                                        <div class="fox-pos-card-variant-group" role="group" aria-label="{{ __('pos.fields.color') }}">
                                            <span class="fox-pos-card-variant-label">{{ __('pos.fields.color') }}</span>
                                            <div class="fox-pos-card-colors">
                                                @foreach ($colorGroups as $colorName => $colorVariants)
                                                    @php
                                                        $colorVariant = $colorVariants->firstWhere('size', $selectedVariant['size']) ?? $colorVariants->first();
                                                        $colorHex = $colorVariant['color_hex'] ?? null;
                                                        $hasColorHex = is_string($colorHex) && preg_match('/^#[0-9a-fA-F]{6}$/', $colorHex);
                                                        $colorLabel = trim($colorName) ?: __('pos.fields.color');
                                                    @endphp
                                                    <button type="button" @class(['fox-pos-color-chip', 'is-selected' => $selectedVariant['color'] === $colorVariant['color']])
                                                        @if ($hasColorHex) style="--fox-swatch: {{ $colorHex }}" @endif
                                                        title="{{ $colorLabel }}" aria-label="{{ $colorLabel }}"
                                                        aria-pressed="{{ $selectedVariant['color'] === $colorVariant['color'] ? 'true' : 'false' }}"
                                                        wire:click="selectVariant({{ $product['id'] }}, {{ $colorVariant['id'] }})">
                                                        <span @class(['fox-pos-color-chip-swatch', 'is-unset' => ! $hasColorHex]) aria-hidden="true"></span>
                                                        <span>{{ $colorLabel }}</span>
                                                    </button>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endif
                                </div>
                                <div class="fox-pos-product-price">
                                    <strong><bdi>{{ \App\Models\MoneyFormatter::amount($selectedVariant['price']) }} {{ __('pos.currency') }}</bdi></strong>
                                    <span>{{ (float) $selectedVariant['available'] <= 0 ? __('pos.ui.out_of_stock') : __('pos.catalog.stock_count', ['count' => (string) \Brick\Math\BigDecimal::of($selectedVariant['available'])->strippedOfTrailingZeros()]) }}</span>
                                </div>
                                <div @class(['fox-pos-product-actions', 'has-stock-request' => $canCheckoutPos])>
                                    <button
                                        class="fox-pos-add-button"
                                        type="button"
                                        x-on:click="$wire.addProduct({{ $product['id'] }}, {{ $selectedVariant['id'] }})"
                                        @disabled((float) $selectedVariant['available'] <= 0 || ! $canCheckoutPos)
                                        wire:loading.attr="disabled"
                                        wire:target="addProduct"
                                    >
                                        @svg('heroicon-o-plus')
                                        {{ (float) $selectedVariant['available'] <= 0 ? __('pos.ui.out_of_stock') : __('pos.actions.add_to_cart') }}
                                    </button>
                                    @if ($canCheckoutPos)
                                        <button
                                            class="fox-pos-stock-request-button"
                                            type="button"
                                            wire:click="openStockRequest({{ $product['id'] }}, {{ $selectedVariant['id'] }})"
                                            wire:loading.attr="disabled"
                                            wire:target="openStockRequest,submitStockRequest"
                                        >
                                            @svg('heroicon-o-cube')
                                            <span>{{ __('pos.stock_requests.action') }}</span>
                                        </button>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>

                    <x-pos-pagination :page="$this->products['page']" :last-page="$this->products['last_page']" :total="$this->products['total']"
                        page-action="setPage" previous-action="previousPage" next-action="nextPage" :aria-label="__('pos.catalog.pagination')" />
                @endif
            </main>
            @if ($this->showStockRequest)
                <div class="fox-pos-modal-backdrop fox-pos-stock-request-backdrop" wire:click.self="$set('showStockRequest', false)">
                    <section
                        class="fox-pos-payment-modal fox-pos-stock-request-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="pos-stock-request-heading"
                    >
                        <header class="fox-pos-stock-request-heading">
                            <span class="fox-pos-stock-request-heading-icon" aria-hidden="true">@svg('heroicon-o-cube')</span>
                            <h2 id="pos-stock-request-heading">{{ __('pos.stock_requests.action') }}</h2>
                            <button type="button" class="fox-pos-drawer-close" wire:click="$set('showStockRequest', false)" aria-label="{{ __('pos.actions.close') }}">
                                @svg('heroicon-o-x-mark')
                            </button>
                        </header>
                        <div class="fox-pos-stock-request-variant">
                            <img
                                src="{{ $this->stockRequestVariantImage ?: asset('images/product-placeholder.svg') }}"
                                alt="{{ $this->stockRequestProductName }}"
                                loading="lazy"
                            >
                            <div class="fox-pos-stock-request-identity">
                                <strong title="{{ $this->stockRequestVariantLabel }}">{{ $this->stockRequestProductName }}</strong>
                                <div class="fox-pos-stock-request-attributes">
                                    @if ($this->stockRequestColor !== '')
                                        <span>{{ __('pos.fields.color') }}: {{ $this->stockRequestColor }}</span>
                                    @endif
                                    @if ($this->stockRequestSize !== '')
                                        <span>{{ __('pos.fields.size') }}: {{ $this->stockRequestSize }}</span>
                                    @endif
                                </div>
                            </div>
                            @if ((float) $this->stockRequestAvailableQuantity <= 0)
                                <span class="fox-pos-stock-request-badge">{{ __('pos.ui.out_of_stock') }}</span>
                            @endif
                        </div>
                        <div class="fox-pos-stock-request-quantity-grid">
                            <label class="fox-pos-stock-request-quantity">
                                <span>{{ __('pos.stock_requests.requested_quantity') }} <b aria-hidden="true">*</b></span>
                                <div class="fox-pos-stock-request-stepper">
                                    <button
                                        type="button"
                                        aria-label="{{ __('pos.actions.decrease_quantity') }}"
                                        x-on:click="$refs.stockRequestQuantity.value = Math.max(1, Math.trunc(Number($refs.stockRequestQuantity.value || 1)) - 1); $refs.stockRequestQuantity.dispatchEvent(new Event('input', { bubbles: true }))"
                                    >−</button>
                                    <input
                                        x-ref="stockRequestQuantity"
                                        type="number"
                                        min="1"
                                        step="1"
                                        inputmode="numeric"
                                        x-on:keydown="if (['.', ',', 'e', 'E', '+', '-'].includes($event.key)) $event.preventDefault()"
                                        wire:model="stockRequestQuantity"
                                        required
                                    >
                                    <button
                                        type="button"
                                        aria-label="{{ __('pos.actions.increase_quantity') }}"
                                        x-on:click="$refs.stockRequestQuantity.value = Math.max(1, Math.trunc(Number($refs.stockRequestQuantity.value || 0)) + 1); $refs.stockRequestQuantity.dispatchEvent(new Event('input', { bubbles: true }))"
                                    >+</button>
                                </div>
                                @error('requested_quantity')
                                    <small class="fox-pos-return-error" role="alert">{{ $message }}</small>
                                @enderror
                            </label>
                            <div class="fox-pos-stock-request-available">
                                @svg('heroicon-o-cube')
                                <span>{{ __('pos.stock_requests.available_at_request') }}</span>
                                <strong @class(['is-empty' => (float) $this->stockRequestAvailableQuantity <= 0])>
                                    <bdi>{{ \Brick\Math\BigDecimal::of($this->stockRequestAvailableQuantity)->strippedOfTrailingZeros() }}</bdi>
                                </strong>
                            </div>
                        </div>
                        <label class="fox-pos-stock-request-notes">
                            <span>{{ __('pos.stock_requests.notes_optional') }}</span>
                            <textarea wire:model="stockRequestNotes" rows="3" maxlength="16000"></textarea>
                        </label>
                        <div class="fox-pos-stock-request-actions">
                            <button type="button" class="fox-pos-button fox-pos-stock-request-cancel" wire:click="$set('showStockRequest', false)">
                                @svg('heroicon-o-x-mark')
                                {{ __('pos.actions.cancel') }}
                            </button>
                            <button
                                type="button"
                                class="fox-pos-button fox-pos-button--primary fox-pos-stock-request-submit"
                                wire:click="submitStockRequest"
                                wire:loading.attr="disabled"
                                wire:target="submitStockRequest"
                            >
                                @svg('heroicon-o-paper-airplane')
                                {{ __('pos.stock_requests.submit') }}
                            </button>
                        </div>
                    </section>
                </div>
            @endif
            @endisland
        </div>
        @endif

        @if (false)
        <section
            class="fox-pos-stock-explorer"
            data-pos-stock-explorer
            aria-labelledby="pos-stock-explorer-heading"
            @if (! $this->showStockExplorer) hidden @endif
        >
            <header class="fox-pos-stock-explorer-header">
                <div>
                    <p>{{ __('pos.stock_explorer.subtitle') }}</p>
                    <h2 id="pos-stock-explorer-heading">{{ __('pos.stock_explorer.title') }}</h2>
                </div>
                <div class="fox-pos-stock-explorer-context">
                    <span class="fox-pos-stock-explorer-location">@svg('heroicon-o-map-pin') {{ $this->branchName }}</span>
                    <span data-pos-online>{{ __('pos.stock_explorer.online') }}</span>
                    <span>{{ __('pos.stock_explorer.last_refresh') }}: <bdi>{{ $this->stockExplorerRefreshedAt }}</bdi></span>
                    <button type="button" class="fox-pos-button" wire:click="refreshStockExplorer" wire:loading.attr="disabled">
                        @svg('heroicon-o-arrow-path')
                        {{ __('pos.stock_explorer.refresh') }}
                    </button>
                </div>
            </header>

            <div class="fox-pos-location-overview" aria-label="{{ __('pos.stock_explorer.locations') }}">
                @foreach ($this->stockExplorerLocations as $location)
                    <button
                        type="button"
                        @class(['fox-pos-location-card', 'is-current' => $location['is_current'], 'is-selected' => $this->stockExplorerLocationId === $location['id']])
                        wire:click="$set('stockExplorerLocationId', {{ $location['id'] }})"
                        aria-pressed="{{ $this->stockExplorerLocationId === $location['id'] ? 'true' : 'false' }}"
                    >
                        @svg($location['type'] === 'warehouse' ? 'heroicon-o-building-storefront' : 'heroicon-o-building-office')
                        <span>
                            <strong>{{ $location['name'] }}</strong>
                            <small>{{ $location['is_current'] ? __('pos.stock_explorer.current_location') : __('pos.stock_explorer.location_types.'.$location['type']) }}</small>
                        </span>
                    </button>
                @endforeach
            </div>

            <div class="fox-pos-stock-explorer-toolbar">
                <label class="fox-pos-stock-explorer-unified-search">
                    @svg('heroicon-o-magnifying-glass')
                    <span class="sr-only">{{ __('pos.stock_explorer.filters.name') }}، {{ __('pos.stock_explorer.filters.sku') }}، {{ __('pos.stock_explorer.filters.barcode') }}</span>
                    <input
                        data-stock-search-name
                        type="search"
                        wire:model.live.debounce.300ms="stockExplorerQuery"
                        placeholder="{{ __('pos.stock_explorer.filters.unified_placeholder') }}"
                    >
                    @if ($this->stockExplorerQuery !== '')
                        <button type="button" wire:click="$set('stockExplorerQuery', '')" aria-label="{{ __('pos.stock_explorer.filters.clear') }}">@svg('heroicon-o-x-mark')</button>
                    @endif
                    <button type="button" class="fox-pos-barcode-action" aria-label="{{ __('pos.stock_explorer.filters.barcode') }}" title="{{ __('pos.stock_explorer.filters.barcode') }}">@svg('heroicon-o-qr-code')</button>
                </label>
                <select wire:model.live="stockExplorerBrandId" aria-label="{{ __('pos.stock_explorer.filters.brand') }}">
                    <option value="">{{ __('pos.stock_explorer.filters.all_brands') }}</option>
                    @foreach ($this->stockExplorerFilterOptions['brands'] as $brand)
                        <option value="{{ $brand['id'] }}">{{ $brand['name'] }}</option>
                    @endforeach
                </select>
                <select wire:model.live="stockExplorerCategoryId" aria-label="{{ __('pos.stock_explorer.filters.category') }}">
                    <option value="">{{ __('pos.stock_explorer.filters.all_categories') }}</option>
                    @foreach ($this->stockExplorerFilterOptions['categories'] as $category)
                        <option value="{{ $category['id'] }}">{{ $category['name'] }}</option>
                    @endforeach
                </select>
                <select wire:model.live="stockExplorerSizeId" aria-label="{{ __('pos.fields.size') }}">
                    <option value="">{{ __('pos.stock_explorer.filters.all_sizes') }}</option>
                    @foreach ($this->stockExplorerFilterOptions['sizes'] as $size)
                        <option value="{{ $size['id'] }}">{{ $size['name'] }}</option>
                    @endforeach
                </select>
                <select wire:model.live="stockExplorerColorId" aria-label="{{ __('pos.fields.color') }}">
                    <option value="">{{ __('pos.stock_explorer.filters.all_colors') }}</option>
                    @foreach ($this->stockExplorerFilterOptions['colors'] as $color)
                        <option value="{{ $color['id'] }}">{{ $color['name'] }}</option>
                    @endforeach
                </select>
                <select wire:model.live="stockExplorerLocationId" aria-label="{{ __('pos.stock_explorer.locations') }}">
                    <option value="">{{ __('pos.stock_explorer.locations') }}</option>
                    @foreach ($this->stockExplorerLocations as $location)
                        <option value="{{ $location['id'] }}">{{ $location['name'] }}</option>
                    @endforeach
                </select>
                <label class="fox-pos-stock-explorer-check"><input type="checkbox" wire:model.live="stockExplorerAvailableOnly"> {{ __('pos.stock_explorer.filters.available_only') }}</label>
                <label class="fox-pos-stock-explorer-check"><input type="checkbox" wire:model.live="stockExplorerOutOfStock"> {{ __('pos.stock_explorer.filters.out_of_stock') }}</label>
                <button type="button" class="fox-pos-button" wire:click="clearStockExplorerFilters">{{ __('pos.stock_explorer.filters.clear') }}</button>
                <button type="button" class="fox-pos-mobile-filter-button" data-pos-open-stock-filters>
                    @svg('heroicon-o-adjustments-horizontal')
                    {{ __('pos.stock_explorer.filters.title') }}
                    @if (($this->stockExplorerBrandId !== null ? 1 : 0) + ($this->stockExplorerCategoryId !== null ? 1 : 0) + ($this->stockExplorerSizeId !== null ? 1 : 0) + ($this->stockExplorerColorId !== null ? 1 : 0) + ($this->stockExplorerLocationId !== null ? 1 : 0) + ($this->stockExplorerAvailableOnly ? 1 : 0) + ($this->stockExplorerOutOfStock ? 1 : 0) > 0)
                        <span>{{ ($this->stockExplorerBrandId !== null ? 1 : 0) + ($this->stockExplorerCategoryId !== null ? 1 : 0) + ($this->stockExplorerSizeId !== null ? 1 : 0) + ($this->stockExplorerColorId !== null ? 1 : 0) + ($this->stockExplorerLocationId !== null ? 1 : 0) + ($this->stockExplorerAvailableOnly ? 1 : 0) + ($this->stockExplorerOutOfStock ? 1 : 0) }}</span>
                    @endif
                </button>
                <div class="fox-pos-stock-explorer-view">
                    <button type="button" @class(['is-selected' => $this->stockExplorerViewMode === 'grid']) wire:click="$set('stockExplorerViewMode', 'grid')" aria-label="{{ __('pos.stock_explorer.grid') }}">@svg('heroicon-o-squares-2x2')</button>
                    <button type="button" @class(['is-selected' => $this->stockExplorerViewMode === 'list']) wire:click="$set('stockExplorerViewMode', 'list')" aria-label="{{ __('pos.stock_explorer.list') }}">@svg('heroicon-o-list-bullet')</button>
                </div>
            </div>

            <div class="fox-pos-stock-explorer-count">
                <strong>{{ $this->stockExplorerResults['total'] }}</strong>
                {{ __('pos.stock_explorer.results') }}
            </div>

            @if ($this->stockExplorerResults['items'] === [])
                <div class="fox-pos-stock-explorer-empty">
                    @svg('heroicon-o-magnifying-glass')
                    <strong>{{ __('pos.stock_explorer.no_results') }}</strong>
                    <span>{{ __('pos.stock_explorer.no_results_hint') }}</span>
                </div>
            @elseif ($this->stockExplorerViewMode === 'list')
                <div class="fox-pos-stock-explorer-list">
                    @foreach ($this->stockExplorerResults['items'] as $product)
                        <article class="fox-pos-stock-explorer-list-row" wire:key="stock-list-{{ $product['id'] }}">
                            <img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" loading="lazy">
                            <div><strong>{{ $product['name'] }}</strong><small>{{ $product['brand'] }} · {{ $product['category'] }}</small></div>
                            <div><small>{{ __('pos.stock_explorer.current') }}</small><strong>{{ $product['available_current'] }}</strong></div>
                            <div><small>{{ __('pos.stock_explorer.across_locations') }}</small><strong>{{ $product['available_all'] }} · {{ $product['location_count'] }}</strong></div>
                            <button type="button" class="fox-pos-button fox-pos-button--primary" wire:click="openStockExplorerDetails({{ $product['id'] }})">{{ __('pos.stock_explorer.view_details') }}</button>
                        </article>
                    @endforeach
                </div>
            @else
                <div class="fox-pos-stock-explorer-grid">
                    @foreach ($this->stockExplorerResults['items'] as $product)
                        <article class="fox-pos-stock-explorer-card" wire:key="stock-card-{{ $product['id'] }}">
                            <img src="{{ $product['image'] }}" alt="{{ $product['name'] }}" loading="lazy">
                            <div class="fox-pos-stock-explorer-card-body">
                                <strong>{{ $product['name'] }}</strong>
                                <small>{{ $product['brand'] }} · {{ $product['category'] }}</small>
                                @if ($product['sku'])
                                    <small><bdi>{{ $product['sku'] }}</bdi></small>
                                @endif
                                <span class="fox-pos-stock-explorer-price"><bdi>{{ \App\Models\MoneyFormatter::amount($product['price_min']) }}{{ $product['price_max'] !== $product['price_min'] ? ' – '.\App\Models\MoneyFormatter::amount($product['price_max']) : '' }} {{ __('pos.currency') }}</bdi></span>
                                <dl>
                                    <div><dt>{{ __('pos.stock_explorer.current') }}</dt><dd><bdi>{{ $product['available_current'] }}</bdi></dd></div>
                                    <div><dt>{{ __('pos.stock_explorer.across_locations') }}</dt><dd><bdi>{{ $product['available_all'] }}</bdi></dd></div>
                                    <div><dt>{{ __('pos.stock_explorer.location_count') }}</dt><dd>{{ $product['location_count'] }}</dd></div>
                                </dl>
                                <button type="button" class="fox-pos-button fox-pos-button--primary" wire:click="openStockExplorerDetails({{ $product['id'] }})">{{ __('pos.stock_explorer.view_details') }}</button>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            <x-pos-pagination :page="$this->stockExplorerResults['page']" :last-page="$this->stockExplorerResults['last_page']" :total="$this->stockExplorerResults['total']"
                property="stockExplorerPage" :aria-label="__('pos.stock_explorer.pagination')" />

            @if ($this->showStockExplorerDetails && $this->stockExplorerDetails)
                @php($details = $this->stockExplorerDetails)
                <div class="fox-pos-modal-backdrop" wire:click.self="closeStockExplorerDetails">
                    <section class="fox-pos-stock-explorer-drawer" role="dialog" aria-modal="true" aria-labelledby="pos-stock-matrix-heading">
                        <header class="fox-pos-drawer-heading">
                            <div>
                                <p>{{ $details['brand'] }} · {{ $details['category'] }}</p>
                                <h2 id="pos-stock-matrix-heading">{{ $details['name'] }}</h2>
                            </div>
                            <button type="button" class="fox-pos-drawer-close" wire:click="closeStockExplorerDetails" aria-label="{{ __('pos.actions.close') }}">@svg('heroicon-o-x-mark')</button>
                        </header>
                        <div class="fox-pos-stock-gallery">
                            @forelse ($details['images'] as $image)
                                <img src="{{ $image }}" alt="{{ $details['name'] }}" loading="lazy">
                            @empty
                                <img src="{{ asset('images/product-placeholder.svg') }}" alt="{{ $details['name'] }}">
                            @endforelse
                        </div>
                        <dl class="fox-pos-stock-explorer-summary">
                            <div><dt>{{ __('pos.stock_explorer.sku') }}</dt><dd><bdi>{{ $details['sku'] ?: '—' }}</bdi></dd></div>
                            <div><dt>{{ __('pos.stock_explorer.total_available') }}</dt><dd><bdi>{{ $details['total_available'] }}</bdi></dd></div>
                        </dl>
                        @php($detailColors = collect($details['matrix'])->filter(fn (array $row): bool => filled($row['color']))->unique('color_id')->values())
                        @if ($detailColors->isNotEmpty())
                            <div class="fox-pos-card-colors" role="group" aria-label="{{ __('pos.fields.color') }}">
                                <button type="button" @class(['fox-pos-color-swatch', 'is-selected' => $this->stockExplorerDetailColorId === null]) wire:click="$set('stockExplorerDetailColorId', null)" title="{{ __('pos.stock_explorer.filters.all_colors') }}" aria-label="{{ __('pos.stock_explorer.filters.all_colors') }}"></button>
                                @foreach ($detailColors as $color)
                                    <button type="button"
                                        @class(['fox-pos-color-swatch', 'is-selected' => $this->stockExplorerDetailColorId === $color['color_id']])
                                        @if (filled($color['color_hex'])) style="--fox-swatch: {{ $color['color_hex'] }}" @endif
                                        wire:click="$set('stockExplorerDetailColorId', {{ $color['color_id'] }})"
                                        title="{{ $color['color'] }}" aria-label="{{ $color['color'] }}"></button>
                                @endforeach
                            </div>
                        @endif
                        <div class="fox-pos-stock-matrix-wrap">
                            <table class="fox-pos-stock-matrix">
                                <thead>
                                    <tr>
                                        <th>{{ __('pos.stock_explorer.variant') }}</th>
                                        @foreach ($details['locations'] as $location)
                                            <th @class(['is-current' => $location['is_current']])>
                                                {{ $location['name'] }}
                                                @if ($location['is_current'])<small>{{ __('pos.stock_explorer.current_location') }}</small>@endif
                                            </th>
                                        @endforeach
                                        <th>{{ __('pos.stock_explorer.variant_total') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($details['matrix'] as $row)
                                        @if ($this->stockExplorerDetailColorId === null || (int) ($row['color_id'] ?? 0) === $this->stockExplorerDetailColorId)
                                            <tr>
                                                <th>
                                                    <strong>{{ $row['size'] ?: ($row['color'] ?: __('pos.stock_explorer.standard_variant')) }}</strong>
                                                    @if ($row['color'])<small>{{ __('pos.fields.color') }}: {{ $row['color'] }}</small>@endif
                                                    @if ($row['size'])<small>{{ __('pos.fields.size') }}: {{ $row['size'] }}</small>@endif
                                                </th>
                                                @foreach ($details['locations'] as $location)
                                                    @php($cell = $row['cells'][$location['id']])
                                                    <td @class(['is-current' => $location['is_current'], 'stock-low' => $cell['status'] === 'low', 'stock-out' => $cell['status'] === 'out'])>
                                                        <strong><bdi>{{ $cell['available'] }}</bdi></strong>
                                                        <small><bdi>{{ __('pos.stock_explorer.on_hand') }} {{ $cell['on_hand'] }}</bdi></small>
                                                    </td>
                                                @endforeach
                                                <td><strong><bdi>{{ $row['total_available'] }}</bdi></strong></td>
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <th>{{ __('pos.stock_explorer.location_total') }}</th>
                                        @foreach ($details['locations'] as $location)
                                            <td><strong><bdi>{{ $details['location_totals'][$location['id']] }}</bdi></strong></td>
                                        @endforeach
                                        <td><strong><bdi>{{ $details['total_available'] }}</bdi></strong></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>

                        @if ($details['unknown'] !== [])
                            <section class="fox-pos-unknown-stock" aria-label="{{ __('pos.stock_explorer.unknown_size') }}">
                                <h3>{{ __('pos.stock_explorer.unknown_size') }}</h3>
                                @foreach ($details['unknown'] as $unknown)
                                    <div>
                                        <strong>{{ __('pos.stock_explorer.unknown_not_sellable') }}</strong>
                                        @foreach ($details['locations'] as $location)
                                            <span>{{ $location['name'] }}: <bdi>{{ $unknown['by_location'][$location['id']] }}</bdi></span>
                                        @endforeach
                                    </div>
                                @endforeach
                            </section>
                        @endif

                        @if ($details['matrix'] !== [])
                            <div class="fox-pos-stock-explorer-request-actions">
                                @foreach ($details['matrix'] as $row)
                                    @if ($this->stockExplorerDetailColorId === null || (int) ($row['color_id'] ?? 0) === $this->stockExplorerDetailColorId)
                                        <button type="button" class="fox-pos-button" wire:click="openStockExplorerStockRequest({{ $row['id'] }})">
                                            @svg('heroicon-o-cube')
                                            {{ __('pos.stock_requests.action') }} — {{ $row['size'] ?: ($row['color'] ?: __('pos.stock_explorer.standard_variant')) }}
                                        </button>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </section>
                </div>
            @endif
        </section>
        @endif

        @island(name: 'payment', always: true)
        <div @if (! $this->showCheckout) hidden @endif>
            @if ($this->showCheckout)
                @php($selectedMethodId = array_key_first($this->tenders))
                @php($requiredReferenceMethodIds = collect($this->checkoutMethods)->filter(fn (array $method): bool => $method['requires_reference'])->pluck('id')->map(fn ($id): string => (string) $id)->values()->all())
                <div class="fox-pos-modal-backdrop" wire:click.self="$set('showCheckout', false)">
                    <section
                        class="fox-pos-payment-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="pos-payment-heading"
                        wire:key="pos-payment-{{ $selectedMethodId }}-{{ (int) ($selectedMethod['requires_reference'] ?? false) }}"
                        x-data="{
                            requiredReferenceMethodIds: @js($requiredReferenceMethodIds),
                            referenceMissingFor(methodId) {
                                const tender = $wire.tenders?.[methodId];
                                return this.requiredReferenceMethodIds.includes(String(methodId))
                                    && Number(tender?.amount ?? 0) > 0
                                    && !String(tender?.external_reference ?? '').trim();
                            },
                            referenceMissing() {
                                return Object.keys($wire.tenders ?? {}).some((methodId) => this.referenceMissingFor(methodId));
                            }
                        }"
                    >
                        <header>
                            <div>
                                <p>{{ __('pos.actions.checkout') }}</p>
                                <h2 id="pos-payment-heading">{{ __('pos.payment.title') }}</h2>
                            </div>
                            <button type="button" class="fox-pos-remove" wire:click="$set('showCheckout', false)" aria-label="{{ __('pos.actions.close') }}">@svg('heroicon-o-x-mark')</button>
                        </header>
                        @if ($errors->any())
                            <div class="fox-pos-errors" role="alert">
                                <strong>{{ __('pos.validation.review_errors') }}</strong>
                                <ul>
                                    @foreach ($errors->all() as $error)
                                        <li>{{ preg_match('/[0-9a-f]{8}-[0-9a-f-]{27,}|SQLSTATE|Exception|\b\w+_id\b|idempotency/i', $error) ? __('pos.offline.syncErrorHelp') : $error }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        <div class="fox-pos-payment-total">
                            <span>{{ __('pos.cart.net_total') }}</span>
                            <strong><bdi>{{ \App\Models\MoneyFormatter::amount($this->cartQuote['total_amount']) }} {{ __('pos.currency') }}</bdi></strong>
                            <span>{{ __('pos.payment.surcharge') }}</span>
                            <strong><bdi>{{ \App\Models\MoneyFormatter::amount($this->checkoutTotals['surcharge']) }} {{ __('pos.currency') }}</bdi></strong>
                            <span>{{ __('pos.payment.final_payable') }}</span>
                            <strong><bdi>{{ \App\Models\MoneyFormatter::amount($this->checkoutTotals['payable']) }} {{ __('pos.currency') }}</bdi></strong>
                        </div>
                        <div class="fox-pos-payment-customer">
                            @if ($this->canSelectCustomer)
                                <label>{{ __('pos.payment.customer') }}
                                    <input type="search" wire:model.live.debounce.300ms="customerSearch" placeholder="{{ __('pos.payment.search_customer') }}">
                                </label>
                                <label>{{ __('pos.payment.customer') }}
                                    <select wire:model.live="customerId">
                                        <option value="">{{ __('pos.payment.walk_in') }}</option>
                                        @foreach ($this->customers as $customer)
                                            <option value="{{ $customer['id'] }}">{{ $customer['name'] }}{{ $customer['phone'] ? ' — '.$customer['phone'] : '' }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif
                            <label>{{ __('pos.payment.customer_name') }}<input type="text" wire:model.blur="customerName" maxlength="255" @readonly($this->customerId !== null)></label>
                            <label>{{ __('pos.payment.customer_phone') }}<input type="text" wire:model.blur="customerPhone" maxlength="30" dir="ltr" @readonly($this->customerId !== null)></label>
                        </div>

                        <div class="fox-pos-tenders">
                            <div class="fox-pos-tender-heading">
                                <h3>{{ __('pos.payment.methods') }}</h3>
                                <label>{{ __('pos.payment.select_method') }}
                                    <select wire:change="selectPaymentMethod($event.target.value)">
                                        @foreach ($this->checkoutMethods as $method)
                                            <option value="{{ $method['id'] }}" @selected((int) array_key_first($this->tenders) === (int) $method['id'])>
                                                {{ $method['name'] }}
                                            </option>
                                        @endforeach
                                    </select>
                                </label>
                            </div>
                            <div class="fox-pos-tender-tools">
                                @if ($this->additionalCheckoutMethods !== [])
                                    <button
                                        class="fox-pos-button"
                                        type="button"
                                        wire:click="beginAddPaymentMethod"
                                        @disabled(! \Brick\Math\BigDecimal::of($this->checkoutTotals['remaining'])->isPositive() || $this->showAdditionalPaymentMethodSelector)
                                    >{{ __('pos.payment.add_another_method') }}</button>
                                @endif
                                @if ($this->showAdditionalPaymentMethodSelector)
                                    <label>
                                        <span>{{ __('pos.payment.select_additional_method') }}</span>
                                        <select wire:model.live="pendingPaymentMethodId">
                                            <option value="">{{ __('pos.payment.select_method') }}</option>
                                            @foreach ($this->additionalCheckoutMethods as $method)
                                                <option value="{{ $method['id'] }}">{{ $method['name'] }}</option>
                                            @endforeach
                                        </select>
                                    </label>
                                    <button class="fox-pos-button" type="button" wire:click="addPaymentMethod" @disabled($this->pendingPaymentMethodId === null)>
                                        {{ __('pos.payment.add_selected_method') }}
                                    </button>
                                    <button class="fox-pos-button" type="button" wire:click="cancelAddPaymentMethod">
                                        {{ __('pos.actions.cancel') }}
                                    </button>
                                @endif
                            </div>
                            <div class="fox-pos-allocation-summary">
                                <div>
                                    <span>{{ __('pos.payment.allocated_amount') }}</span>
                                    <strong><bdi>{{ \App\Models\MoneyFormatter::amount($this->checkoutTotals['allocated']) }} {{ __('pos.currency') }}</bdi></strong>
                                </div>
                                <div @class(['is-overallocated' => \Brick\Math\BigDecimal::of($this->checkoutTotals['remaining'])->isNegative()])>
                                    <span>{{ __('pos.payment.remaining_amount') }}</span>
                                    <strong><bdi>{{ \App\Models\MoneyFormatter::amount($this->checkoutTotals['remaining']) }} {{ __('pos.currency') }}</bdi></strong>
                                </div>
                                @if (\Brick\Math\BigDecimal::of($this->checkoutTotals['cash_allocation'])->isPositive())
                                    <div>
                                        <span>{{ __('pos.receipt.change') }}</span>
                                        <strong><bdi>{{ \App\Models\MoneyFormatter::amount($this->checkoutTotals['cash_change']) }} {{ __('pos.currency') }}</bdi></strong>
                                    </div>
                                @endif
                            </div>
                            @foreach ($this->tenders as $methodId => $tender)
                                @php($method = collect($this->checkoutMethods)->firstWhere('id', (int) $methodId))
                                @if ($method)
                                    <article class="fox-pos-tender-row">
                                        <div>
                                            <strong>{{ $method['name'] }}</strong>
                                            @if ($method['account_name'] !== null)
                                                <small>{{ $method['account_name'] }}</small>
                                            @endif
                                        </div>
                                        @if (count($this->tenders) > 1)
                                            <button type="button" class="fox-pos-remove" wire:click="removePaymentMethod({{ $methodId }})">{{ __('pos.actions.remove') }}</button>
                                        @endif
                                        <label>
                                            <span>{{ __('pos.payment.applied_amount') }}</span>
                                            <input type="number" step="0.01" min="0" max="{{ $this->checkoutTotals['max_amounts'][$methodId] ?? $this->cartQuote['total_amount'] }}" inputmode="decimal" wire:model.live.debounce.200ms="tenders.{{ $methodId }}.amount">
                                        </label>
                                        @if ($method['surcharge_enabled'])
                                            <div class="col-span-full grid gap-1">
                                                <small>{{ __('pos.payment.surcharge_rule', ['type' => __('pos.discount_types.'.$method['surcharge_type']), 'value' => rtrim(rtrim($method['surcharge_value'], '0'), '.')]) }}</small>
                                                <small>{{ __('pos.payment.surcharge') }}: <bdi>{{ \App\Models\MoneyFormatter::amount($this->checkoutTotals['method_surcharges'][$methodId] ?? 0) }} {{ __('pos.currency') }}</bdi></small>
                                            </div>
                                        @endif
                                        @if ($method['requires_reference'])
                                            <label>
                                                <span>{{ __('pos.payment.reference') }} <span aria-hidden="true">*</span></span>
                                                <input
                                                    type="text"
                                                    maxlength="191"
                                                    aria-describedby="pos-payment-reference-error-{{ $methodId }}"
                                                    x-bind:aria-invalid="referenceMissingFor({{ (int) $methodId }})"
                                                    wire:model="tenders.{{ $methodId }}.external_reference"
                                                >
                                                <small id="pos-payment-reference-error-{{ $methodId }}" x-show="referenceMissingFor({{ (int) $methodId }})" role="status">
                                                    {{ __('payment_methods.validation.reference') }}
                                                </small>
                                            </label>
                                        @endif
                                    </article>
                                    @if ($method['type'] === 'cash' && \Brick\Math\BigDecimal::of($this->checkoutTotals['cash_allocation'])->isPositive())
                                        <label class="fox-pos-cash-received">
                                            <span>{{ __('pos.payment.cash_received') }}</span>
                                            <input type="number" step="0.01" min="0" inputmode="decimal" wire:model.blur="cashReceived">
                                        </label>
                                    @endif
                                @endif
                            @endforeach
                        </div>

                        <footer>
                            <button class="fox-pos-button" type="button" wire:click="$set('showCheckout', false)">{{ __('pos.actions.cancel') }}</button>
                            <button
                                class="fox-pos-button fox-pos-button--primary"
                                type="button"
                                x-on:click="if (!referenceMissing() && @js($this->checkoutTotals['fully_allocated']) && @js($this->checkoutTotals['valid_cash_received'])) $wire.checkout()"
                                x-bind:disabled="referenceMissing() || !@js($this->checkoutTotals['fully_allocated']) || !@js($this->checkoutTotals['valid_cash_received']) || $wire.tenders === null || Object.keys($wire.tenders).length < 1"
                                wire:loading.attr="disabled"
                                wire:target="checkout"
                                @disabled($this->tenders === [] || ! $this->checkoutTotals['fully_allocated'] || ! $this->checkoutTotals['valid_cash_received'] || $this->showAdditionalPaymentMethodSelector || $this->hasMissingTenderReferences())
                            >
                                <span wire:loading.remove wire:target="checkout">{{ __('pos.actions.pay_complete') }}</span>
                                <span wire:loading wire:target="checkout">{{ __('pos.actions.processing') }}</span>
                            </button>
                        </footer>
                    </section>
                </div>
            @endif
        </div>
        @endisland
        </div>
        @if ($this->offlineScope !== null)
            <div data-pos-returns-host wire:ignore></div>
        @endif
    </div>
    @script
    <script>
        import(@js(\Illuminate\Support\Facades\Vite::asset('resources/js/pos-offline.js')))
            .then(() => window.FoxHemaPosOffline.attachOfflineTerminal(
                $wire.$el.querySelector('[data-pos-terminal]'), $wire,
                @js($this->offlineScope), { labels: @js(__('pos.offline')) },
            ))
            .catch((error) => {
                const status = $wire.$el.querySelector('[data-pos-shell-readiness]');
                if (status) {
                    status.textContent = @js(__('pos.shell.assets_unavailable'));
                    status.dataset.state = 'unavailable';
                }
                console.error('POS offline checkout initialization failed', error);
            })
            .then(() => import(@js(\Illuminate\Support\Facades\Vite::asset('resources/js/pos-shell.js'))))
            .then(() => window.FoxHemaPosShell.installOfflineShell(
                $wire.$el.querySelector('[data-pos-terminal]'), @js($this->offlineScope), {
                    worker: @js(route('pos.offline.worker', absolute: false)),
                    terminal: @js(route('filament.admin.pages.pos-terminal', absolute: false)),
                },
            ))
            .catch((error) => {
                const status = $wire.$el.querySelector('[data-pos-shell-readiness]');
                if (status) {
                    status.textContent = @js(__('pos.shell.assets_unavailable'));
                    status.dataset.state = 'unavailable';
                    status.closest('[data-pos-shell-status]').dataset.posShellReason = 'asset-load-failed';
                }
                console.error('POS offline shell initialization failed', error);
            });
    </script>
    @endscript
</x-filament-panels::page>
