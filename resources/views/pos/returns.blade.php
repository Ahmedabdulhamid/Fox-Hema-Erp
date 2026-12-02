<x-filament-panels::page>
    @php($currentSession = $this->currentSession)
    <div
        class="fox-pos-terminal fox-pos-returns-shell"
        data-pos-terminal
        dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}"
        lang="{{ app()->getLocale() }}"
        x-data
        x-load-css="[@js(\Illuminate\Support\Facades\Vite::asset('resources/css/filament/admin/pos-terminal.css'))]"
        x-on:pos-print-receipt.window="$el.querySelector('.fox-pos-receipt:not([hidden]) [data-pos-print-receipt]')?.click()"
        x-on:pos-return-stock-updated.window="
            if (typeof BroadcastChannel === 'function') {
                const channel = new BroadcastChannel(`fox-hema-pos-stock-${$event.detail.branchId}`)
                channel.postMessage({ type: 'stock-updated' })
                channel.close()
            }
        "
    >
        @include('pos.terminal-header', [
            'branding' => $branding,
            'presentation' => [
                'branch_name' => $currentSession?->location?->name ?? '—',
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
        @include('pos.terminal-navigation', ['activeDestination' => 'returns'])

        <div class="fox-pos-returns-workspace">
        <main class="fox-pos-returns-page" aria-labelledby="pos-returns-heading">
            <header class="fox-pos-returns-heading">
                <div>
                    <p>{{ __('pos.fields.branch') }}: <strong>{{ $currentSession?->location?->name ?? '—' }}</strong></p>
                    <h2 id="pos-returns-heading">@svg('heroicon-o-arrow-uturn-left') {{ __('pos.workspace.returns') }}</h2>
                </div>
                @if ($currentSession === null)
                    <p class="fox-pos-returns-shift-notice" role="status">@svg('heroicon-o-information-circle') {{ __('pos.status.no_open_shift') }}</p>
                @endif
            </header>

            @if ($errors->any())
                <div class="fox-pos-returns-error" role="alert">{{ $errors->first() }}</div>
            @endif

            <section class="fox-pos-returns-filters" aria-label="{{ __('pos.invoice_search.title') }}">
                <label class="fox-pos-returns-search">
                    <span>{{ __('pos.invoice_search.search') }}</span>
                    <input type="search" wire:model.live.debounce.350ms="invoiceSearch" autocomplete="off" placeholder="{{ __('pos.invoice_search.search') }}">
                </label>
                <label>
                    <span>{{ __('pos.invoice_search.from') }}</span>
                    <input type="date" wire:model.live="invoiceFrom">
                </label>
                <label>
                    <span>{{ __('pos.invoice_search.until') }}</span>
                    <input type="date" wire:model.live="invoiceUntil">
                </label>
                <label>
                    <span>{{ __('pos.invoice_search.payment_method') }}</span>
                    <select wire:model.live="invoicePaymentMethodId">
                        <option value="">{{ __('pos.invoice_search.all_payment_methods') }}</option>
                        @foreach ($this->invoicePaymentMethods as $methodId => $methodName)
                            <option value="{{ $methodId }}">{{ $methodName }}</option>
                        @endforeach
                    </select>
                </label>
                @if (count($this->invoiceBranches) > 1)
                    <label>
                        <span>{{ __('pos.invoice_search.branch') }}</span>
                        <select wire:model.live="invoiceLocationId">
                            <option value="">{{ __('pos.invoice_search.all_branches') }}</option>
                            @foreach ($this->invoiceBranches as $branchId => $branchName)
                                <option value="{{ $branchId }}">{{ $branchName }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <button class="fox-pos-button" type="button" wire:click="clearFilters">{{ __('pos.stock_explorer.filters.clear') }}</button>
            </section>

            <div class="fox-pos-returns-grid">
                <section class="fox-pos-returns-results" aria-labelledby="pos-returns-results-heading">
                    <header>
                        <h3 id="pos-returns-results-heading">{{ __('pos.invoice_search.title') }}</h3>
                        <span wire:loading wire:target="invoiceSearch,invoiceFrom,invoiceUntil,invoicePaymentMethodId,invoiceLocationId,previousInvoiceSearchPage,nextInvoiceSearchPage">
                            {{ __('pos.invoice_search.loading') }}
                        </span>
                    </header>
                    @if ($this->invoiceSearchResults->isEmpty())
                        <div class="fox-pos-returns-empty">
                            @svg('heroicon-o-document-magnifying-glass')
                            <strong>{{ __('pos.invoice_search.no_invoices') }}</strong>
                        </div>
                    @else
                        <div class="fox-pos-returns-list">
                            @foreach ($this->invoiceSearchResults->items() as $invoice)
                                <button
                                    type="button"
                                    @class(['fox-pos-returns-invoice', 'is-selected' => $selectedInvoiceId === $invoice['id']])
                                    wire:key="pos-returns-invoice-{{ $invoice['id'] }}"
                                    wire:click="selectInvoice({{ $invoice['id'] }})"
                                    aria-pressed="{{ $selectedInvoiceId === $invoice['id'] ? 'true' : 'false' }}"
                                    wire:loading.attr="disabled"
                                    wire:target="selectInvoice"
                                >
                                    <span class="fox-pos-returns-invoice-number"><bdi>{{ $invoice['invoice_number'] }}</bdi></span>
                                    <span><bdi>{{ $invoice['date'] }}</bdi></span>
                                    <span>{{ $invoice['branch'] ?? '—' }}</span>
                                    <span>{{ $invoice['cashier'] ?? '—' }}</span>
                                    <span>{{ implode(', ', $invoice['payment_methods']) ?: '—' }}</span>
                                    <strong><bdi>{{ \App\Models\MoneyFormatter::format($invoice['total'], $invoice['currency']) }}</bdi></strong>
                                    <span @class(['fox-pos-returns-status', 'is-pending' => $invoice['return_status'] === 'pending', 'is-returned' => in_array($invoice['return_status'], ['partial', 'full'], true)])>
                                        {{ __('pos.invoice_search.status.'.$invoice['return_status']) }}
                                    </span>
                                </button>
                            @endforeach
                        </div>
                    @endif
                    @if ($this->invoiceSearchResults->lastPage() > 1)
                        <nav class="fox-pos-returns-pagination" aria-label="{{ __('pos.invoice_search.pagination') }}">
                            <button class="fox-pos-button" type="button" wire:click="previousInvoiceSearchPage" @disabled($invoiceSearchPage <= 1)>
                                {{ __('pos.offline.previousPage') }}
                            </button>
                            <span>{{ __('pos.offline.returnInvoicePage', ['page' => $invoiceSearchPage, 'pages' => $this->invoiceSearchResults->lastPage()]) }}</span>
                            <button class="fox-pos-button" type="button" wire:click="nextInvoiceSearchPage" @disabled($invoiceSearchPage >= $this->invoiceSearchResults->lastPage())>
                                {{ __('pos.offline.nextPage') }}
                            </button>
                        </nav>
                    @endif
                </section>

                <section class="fox-pos-returns-details" aria-labelledby="pos-returns-details-heading" aria-live="polite">
                    @if ($this->selectedInvoice)
                        @php($invoice = $this->selectedInvoice)
                        <header>
                            <div>
                                <p>{{ __('pos.receipt.invoice') }}</p>
                                <h3 id="pos-returns-details-heading"><bdi>{{ $invoice['invoice_number'] }}</bdi></h3>
                            </div>
                            <span @class(['fox-pos-returns-status', 'is-pending' => $invoice['return_status'] === 'pending', 'is-returned' => in_array($invoice['return_status'], ['partial', 'full'], true)])>
                                {{ __('pos.invoice_search.status.'.$invoice['return_status']) }}
                            </span>
                        </header>
                        <dl class="fox-pos-returns-summary">
                            <div><dt>{{ __('pos.receipt.date') }}</dt><dd><bdi>{{ $invoice['date'] ?? '—' }}</bdi></dd></div>
                            <div><dt>{{ __('pos.invoice_search.branch') }}</dt><dd>{{ $invoice['branch'] ?? '—' }}</dd></div>
                            <div><dt>{{ __('pos.invoice_search.cashier') }}</dt><dd>{{ $invoice['cashier'] ?? '—' }}</dd></div>
                            <div><dt>{{ __('pos.invoice_search.payment_method') }}</dt><dd>{{ implode(', ', $invoice['payment_methods']) ?: '—' }}</dd></div>
                            <div><dt>{{ __('pos.invoice_search.total') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($invoice['total'], $invoice['currency']) }}</bdi></dd></div>
                            <div><dt>{{ __('pos.invoice_search.remaining_refundable') }}</dt><dd><bdi>{{ \App\Models\MoneyFormatter::format($invoice['remaining_refundable_amount'], $invoice['currency']) }}</bdi></dd></div>
                        </dl>

                        <div class="fox-pos-returns-products">
                            @foreach ($invoice['items'] as $line)
                                <article class="fox-pos-returns-product" wire:key="pos-returns-detail-{{ $invoice['id'] }}-{{ $line['sales_delivery_item_id'] }}">
                                    <img src="{{ $line['image'] ?: asset('images/product-placeholder.svg') }}" alt="" loading="lazy">
                                    <div>
                                        <strong>{{ $line['product_name'] }}</strong>
                                        <span>{{ collect([$line['color'], $line['size']])->filter()->implode(' · ') ?: '—' }}</span>
                                        <small>{{ __('pos.invoice_search.sold_quantity') }}: <bdi>{{ \App\Models\QuantityFormatter::format($line['sold_quantity']) }}</bdi></small>
                                        <small>{{ __('pos.offline.returnedQuantity') }}: <bdi>{{ \App\Models\QuantityFormatter::format($line['returned_quantity']) }}</bdi></small>
                                        <small>{{ __('pos.invoice_search.remaining_quantity') }}: <bdi>{{ \App\Models\QuantityFormatter::format($line['remaining_quantity']) }}</bdi></small>
                                        <small>{{ __('pos.invoice_search.remaining_refundable') }}: <bdi>{{ \App\Models\MoneyFormatter::format($line['refundable_amount'], $invoice['currency']) }}</bdi></small>
                                    </div>
                                </article>
                            @endforeach
                        </div>

                        <footer class="fox-pos-returns-actions">
                            @if ($invoice['pos_transaction_uuid'] && app(\App\Modules\POS\Services\PosAccess::class)->can($this->actor(), \App\Modules\POS\Services\PosPermissions::VIEW, $invoice['location_id']))
                                <a class="fox-pos-button" href="{{ route('filament.admin.pages.pos-terminal', ['receipt' => $invoice['pos_transaction_uuid']]) }}" target="_blank" rel="noopener">
                                    @svg('heroicon-o-printer') {{ __('pos.invoice_search.reprint') }}
                                </a>
                            @elseif (app(\App\Modules\Sales\Services\SalesAccess::class)->allows($this->actor(), \App\Modules\Sales\Services\SalesPermissions::INVOICES_DOWNLOAD, $invoice['location_id']))
                                <a class="fox-pos-button" href="{{ route('sales.invoices.pdf', ['invoice' => $invoice['uuid'], 'locale' => app()->isLocale('ar') ? 'ar' : 'en']) }}" target="_blank" rel="noopener">
                                    @svg('heroicon-o-printer') {{ __('pos.invoice_search.reprint') }}
                                </a>
                            @endif
                            @if ($invoice['can_return'] && app(\App\Modules\POS\Services\PosAccess::class)->can($this->actor(), \App\Modules\POS\Services\PosPermissions::RETURNS, $invoice['location_id']) && app(\App\Modules\Sales\Services\SalesAccess::class)->allows($this->actor(), \App\Modules\Sales\Services\SalesPermissions::RETURNS_CREATE, $invoice['location_id']))
                                <button
                                    class="fox-pos-button fox-pos-button--primary"
                                    type="button"
                                    wire:click="openReturnModal"
                                    wire:loading.attr="disabled"
                                    wire:target="openReturnModal"
                                    @disabled($currentSession === null)
                                >
                                    @svg('heroicon-o-arrow-uturn-left') {{ __('pos.invoice_search.return_products') }}
                                </button>
                            @endif
                        </footer>
                    @else
                        <div class="fox-pos-returns-empty fox-pos-returns-empty-details">
                            @svg('heroicon-o-receipt-percent')
                            <strong id="pos-returns-details-heading">{{ __('pos.invoice_search.select_invoice') }}</strong>
                        </div>
                    @endif
                </section>
            </div>
        </main>

        @if ($showReturnModal && $this->returnInvoice)
            @php($returnInvoice = $this->returnInvoice)
            <div class="fox-pos-return-modal-backdrop" wire:click.self="closeReturnModal">
                <section class="fox-pos-return-modal" role="dialog" aria-modal="true" aria-labelledby="pos-return-modal-heading">
                    <header class="fox-pos-return-modal-heading">
                        <div>
                            <p>{{ __('pos.invoice_search.return_invoice', ['number' => $returnInvoice['invoice_number']]) }}</p>
                            <h2 id="pos-return-modal-heading">{{ __('pos.invoice_search.return_products') }}</h2>
                        </div>
                        <button class="fox-pos-drawer-close" type="button" wire:click="closeReturnModal" aria-label="{{ __('pos.actions.close') }}">@svg('heroicon-o-x-mark')</button>
                    </header>
                    <form wire:submit="submitPosReturn">
                        @if ($errors->any())
                            <p class="fox-pos-return-modal-notice" role="alert">{{ $errors->first() }}</p>
                        @endif
                        <div class="fox-pos-return-modal-context">
                            <span>{{ $returnInvoice['branch'] ?? '—' }}</span>
                            <span>{{ $returnInvoice['cashier'] ?? '—' }}</span>
                            <span>{{ implode(', ', $returnInvoice['payment_methods']) ?: '—' }}</span>
                            <strong><bdi>{{ \App\Models\MoneyFormatter::format($returnInvoice['total'], $returnInvoice['currency']) }}</bdi></strong>
                        </div>
                        <div class="fox-pos-return-modal-products">
                            @foreach ($returnInvoice['items'] as $line)
                                @php($deliveryId = $line['sales_delivery_item_id'])
                                <article
                                    @class([
                                        'fox-pos-return-modal-product',
                                        'is-selected' => $posReturnLines[$deliveryId]['selected'] ?? false,
                                    ])
                                    wire:key="pos-return-modal-line-{{ $deliveryId }}"
                                >
                                    <label class="fox-pos-return-product-select">
                                        <input
                                            type="checkbox"
                                            wire:model.live="posReturnLines.{{ $deliveryId }}.selected"
                                            aria-label="{{ __('pos.invoice_search.select_item') }}: {{ $line['product_name'] }}"
                                            @disabled((float) $line['remaining_quantity'] <= 0)
                                        >
                                        <img src="{{ $line['image'] ?: asset('images/product-placeholder.svg') }}" alt="" loading="lazy">
                                        <span>{{ __('pos.invoice_search.select_item') }}</span>
                                    </label>
                                    <div class="fox-pos-return-product-info">
                                        <strong>{{ $line['product_name'] }}</strong>
                                        <span>{{ collect([$line['color'], $line['size']])->filter()->implode(' · ') ?: '—' }}</span>
                                        <small>{{ __('pos.invoice_search.sold_quantity') }}: <bdi>{{ \App\Models\QuantityFormatter::format($line['sold_quantity']) }}</bdi></small>
                                        <small>{{ __('pos.offline.returnedQuantity') }}: <bdi>{{ \App\Models\QuantityFormatter::format($line['returned_quantity']) }}</bdi></small>
                                        <small>{{ __('pos.invoice_search.remaining_quantity') }}: <bdi>{{ \App\Models\QuantityFormatter::format($line['remaining_quantity']) }}</bdi></small>
                                    </div>
                                    <div class="fox-pos-return-product-controls">
                                        <label>
                                            <span>{{ __('pos.invoice_search.quantity') }}</span>
                                            <input type="number" min="1" max="{{ $line['remaining_quantity'] }}" step="1"
                                                wire:model.live="posReturnLines.{{ $deliveryId }}.quantity"
                                                @disabled(! ($posReturnLines[$deliveryId]['selected'] ?? false))>
                                        </label>
                                        <label>
                                            <span>{{ __('pos.invoice_search.condition') }}</span>
                                            <select wire:model="posReturnLines.{{ $deliveryId }}.disposition"
                                                @disabled(! ($posReturnLines[$deliveryId]['selected'] ?? false))>
                                                <option value="restock">{{ __('returns.restock') }}</option>
                                                <option value="damaged">{{ __('returns.damaged') }}</option>
                                                <option value="scrap">{{ __('returns.scrap') }}</option>
                                            </select>
                                        </label>
                                    </div>
                                </article>
                            @endforeach
                        </div>
                        @if ($this->selectedReturnLineCount === 0)
                            <p class="fox-pos-return-modal-notice fox-pos-return-select-hint" role="status">
                                @svg('heroicon-o-cursor-arrow-rays')
                                {{ __('pos.invoice_search.select_item_to_continue') }}
                            </p>
                        @endif
                        <div class="fox-pos-return-modal-fields">
                            <label>
                                <span>{{ __('pos.invoice_search.reason') }}</span>
                                <textarea wire:model="posReturnReason" maxlength="255" required></textarea>
                            </label>
                            <label>
                                <span>{{ __('pos.invoice_search.refund_method') }}</span>
                                <select wire:model.live="posRefundPaymentId">
                                    <option value="">{{ __('pos.invoice_search.select_refund_method') }}</option>
                                    @foreach ($returnInvoice['payments'] as $payment)
                                        <option value="{{ $payment['id'] }}">
                                            {{ $payment['method'] }} · {{ \App\Models\MoneyFormatter::format($payment['amount'], $returnInvoice['currency']) }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                            @if ($this->selectedRefundPaymentRequiresReference)
                                <label>
                                    <span>{{ __('payments.fields.external_reference') }}</span>
                                    <input
                                        type="text"
                                        wire:model="posRefundExternalReference"
                                        maxlength="191"
                                        required
                                        autocomplete="off"
                                    >
                                </label>
                            @endif
                        </div>
                        @if ($returnInvoice['payments'] === [])
                            <p class="fox-pos-return-modal-notice">{{ __('pos.invoice_search.no_eligible_refund_method') }}</p>
                        @endif
                        <p class="fox-pos-return-modal-notice">{{ __('pos.invoice_search.online_notice') }}</p>
                        <div class="fox-pos-return-total">
                            <span>{{ __('pos.offline.estimatedRefund') }}</span>
                            <strong><bdi>{{ \App\Models\MoneyFormatter::format($this->returnRefundAmount, $returnInvoice['currency']) }}</bdi></strong>
                        </div>
                        <footer>
                            <button class="fox-pos-button" type="button" wire:click="closeReturnModal">{{ __('pos.actions.cancel') }}</button>
                            <button
                                class="fox-pos-button fox-pos-button--primary"
                                type="submit"
                                wire:loading.attr="disabled"
                                wire:target="submitPosReturn"
                                @disabled($currentSession === null || $this->selectedReturnLineCount === 0)
                            >
                                <span wire:loading.remove wire:target="submitPosReturn">{{ __('pos.invoice_search.confirm') }}</span>
                                <span wire:loading wire:target="submitPosReturn">{{ __('pos.actions.processing') }}</span>
                            </button>
                        </footer>
                    </form>
                </section>
            </div>
        @endif

        @if ($posReturnReceipt)
            @php($receiptSettings = $branding['receipt'])
            @php($businessSettings = $branding['business'])
            @php($localizedReturnReceiptSuffix = app()->isLocale('ar') ? 'ar' : 'en')
            <section class="fox-pos-receipt fox-pos-return-receipt" data-paper-width="{{ $receiptSettings['paper_width'] }}"
                data-receipt-spacing="{{ $receiptSettings['spacing'] }}"
                style="--receipt-font-size: {{ $receiptSettings['font_size'] }}px; --receipt-logo-size: {{ $receiptSettings['logo_size'] }}mm; --receipt-header-align: {{ $receiptSettings['header_alignment'] }}; --receipt-footer-align: {{ $receiptSettings['footer_alignment'] }}; --receipt-separator: {{ $receiptSettings['separator'] }};">
                <button class="fox-pos-button fox-pos-button--primary" type="button" data-pos-print-receipt>{{ __('pos.invoice_search.print_return') }}</button>
                <header class="fox-pos-receipt-header">
                    <div class="fox-pos-receipt-branch">
                        <h2>{{ __('pos.receipt.title') }}</h2>
                        @if ($receiptSettings['show_logo'] && filled($branding['receipt_logo_url']))
                            <img src="{{ $branding['receipt_logo_url'] }}" alt="{{ $businessSettings['name'] }}" class="fox-pos-receipt-logo">
                        @endif
                        @if ($receiptSettings['show_business_name'])
                            <strong>{{ $businessSettings['name'] }}</strong>
                        @endif
                        @if ($receiptSettings['show_branch_name'])
                            <strong>{{ $posReturnReceipt['branch'] }}</strong>
                        @endif
                        @if ($receiptSettings['show_business_address'] && filled($businessSettings['address']))
                            <span>{{ $businessSettings['address'] }}</span>
                        @endif
                        @if ($receiptSettings['show_branch_address'] && filled($posReturnReceipt['branch_address']))
                            <span>{{ $posReturnReceipt['branch_address'] }}</span>
                        @endif
                        @if ($receiptSettings['show_business_phone'] && filled($businessSettings['phone']))
                            <span dir="ltr">{{ $businessSettings['phone'] }}</span>
                        @endif
                        @if ($receiptSettings['show_branch_phone'] && filled($posReturnReceipt['branch_phone']))
                            <span dir="ltr">{{ $posReturnReceipt['branch_phone'] }}</span>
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
                        <div><span>{{ __('pos.receipt.invoice') }}</span><strong><bdi>{{ $posReturnReceipt['invoice_number'] }}</bdi></strong></div>
                        <div><span>{{ __('pos.invoice_search.return_number') }}</span><strong><bdi>{{ $posReturnReceipt['return_number'] }}</bdi></strong></div>
                        <div><span>{{ __('pos.receipt.date') }}</span><strong>{{ $posReturnReceipt['date'] }}</strong></div>
                        @if ($receiptSettings['show_cashier'])
                            <div><span>{{ __('pos.receipt.cashier') }}</span><strong>{{ $posReturnReceipt['cashier'] }}</strong></div>
                        @endif
                    </div>
                </header>
                @php($returnBarcode = app(\App\Modules\Products\Services\VariantBarcode::class)->svg($posReturnReceipt['invoice_number']))
                @if ($returnBarcode)
                    <div class="fox-pos-invoice-barcode" dir="ltr">{!! $returnBarcode !!}</div>
                @endif
                <div class="fox-pos-receipt-lines">
                    @foreach ($posReturnReceipt['items'] as $item)
                        <article class="fox-pos-receipt-line">
                            <div class="fox-pos-receipt-item">
                                <strong>{{ $item['product_name'] }}</strong>
                                <small>{{ __('pos.invoice_search.quantity') }}: <bdi>{{ \App\Models\QuantityFormatter::format($item['quantity']) }}</bdi></small>
                                <small>{{ __('pos.invoice_search.condition') }}: {{ __('returns.'.$item['disposition']) }}</small>
                            </div>
                        </article>
                    @endforeach
                </div>
                @php($returnReceiptStatus = in_array($posReturnReceipt['return_status'], ['draft', 'approved'], true) ? 'pending' : $posReturnReceipt['return_status'])
                <strong>{{ __('pos.invoice_search.return_status') }}: {{ __('pos.invoice_search.status.'.$returnReceiptStatus) }}</strong>
                @if ($posReturnReceipt['credit_note_number'])
                    <p>
                        {{ __('credits.number') }}: <bdi>{{ $posReturnReceipt['credit_note_number'] }}</bdi>
                        @if ($posReturnReceipt['credit_amount'])
                            · {{ __('pos.invoice_search.credit_amount') }}:
                            <bdi>{{ \App\Models\MoneyFormatter::format($posReturnReceipt['credit_amount'], $posReturnReceipt['currency']) }}</bdi>
                        @endif
                    </p>
                @endif
                @if ($posReturnReceipt['refund_number'])
                    <p>
                        {{ __('payments.refund') }}: <bdi>{{ $posReturnReceipt['refund_number'] }}</bdi>
                        @if ($posReturnReceipt['refund_amount'])
                            · <bdi>{{ \App\Models\MoneyFormatter::format($posReturnReceipt['refund_amount'], $posReturnReceipt['currency']) }}</bdi>
                        @endif
                    </p>
                @endif
                <p class="fox-pos-receipt-thanks">{{ $receiptSettings['thank_you_'.$localizedReturnReceiptSuffix] ?: __('pos.receipt.thank_you') }}</p>
                @if (filled($receiptSettings['return_policy_'.$localizedReturnReceiptSuffix]))
                    <p class="fox-pos-receipt-policy">{{ $receiptSettings['return_policy_'.$localizedReturnReceiptSuffix] }}</p>
                @endif
                @if (filled($receiptSettings['footer_text_'.$localizedReturnReceiptSuffix]))
                    <p class="fox-pos-receipt-footer">{{ $receiptSettings['footer_text_'.$localizedReturnReceiptSuffix] }}</p>
                @endif
            </section>
        @endif
        </div>
    </div>
    @script
    <script>
        import(@js(\Illuminate\Support\Facades\Vite::asset('resources/js/pos-offline.js')))
            .catch((error) => console.error('POS receipt printing initialization failed', error));
    </script>
    @endscript
</x-filament-panels::page>
