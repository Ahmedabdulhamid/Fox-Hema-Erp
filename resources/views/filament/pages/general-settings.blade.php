<x-filament-panels::page>
    <form
        wire:submit="save"
        x-data="{
            tab: 'general',
            previewDark: false,
            settings: $wire.entangle('settings'),
            presets: @js($presets),
            applyPreset(name) { Object.assign(this.settings, this.presets[name], { preset: name }); },
            applyPosPreset(name) { const p = this.presets[name]; Object.assign(this.settings, { pos_primary_color: p.primary_color, pos_sidebar_color: p.sidebar_color, pos_topbar_color: p.topbar_color, pos_page_color: p.dashboard_color, pos_surface_color: p.surface_color }); },
        }"
        class="fox-settings space-y-5"
        dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}"
    >
        <nav class="fox-settings-tabs" aria-label="{{ __('appearance.title') }}">
            @foreach(['general' => 'heroicon-o-building-office-2', 'branding' => 'heroicon-o-photo', 'appearance' => 'heroicon-o-swatch', 'pos' => 'heroicon-o-shopping-cart', 'receipt' => 'heroicon-o-receipt-percent', 'login' => 'heroicon-o-lock-closed'] as $tab => $icon)
                <button type="button" :class="{ 'is-active': tab === '{{ $tab }}' }" x-on:click="tab = '{{ $tab }}'">
                    <x-filament::icon :icon="$icon" />
                    {{ __('appearance.tabs.'.$tab) }}
                </button>
            @endforeach
        </nav>

        <section x-show="tab === 'general'" x-cloak>
            <x-filament::section icon="heroicon-o-building-office-2">
                <x-slot name="heading">{{ __('appearance.general.heading') }}</x-slot>
                <x-slot name="description">{{ __('appearance.general.description') }}</x-slot>
                <div class="grid gap-4 md:grid-cols-2">
                    @foreach(['application_name', 'business_name'] as $field)
                        <label class="space-y-2">
                            <span class="text-sm font-semibold">{{ __('appearance.fields.'.$field) }}</span>
                            <x-filament::input.wrapper><x-filament::input x-model="settings.{{ $field }}" maxlength="{{ $field === 'application_name' ? 80 : 120 }}" required /></x-filament::input.wrapper>
                        </label>
                    @endforeach
                    <label class="space-y-2 md:col-span-2"><span class="text-sm font-semibold">{{ __('appearance.fields.business_description') }}</span><x-filament::input.wrapper><textarea class="fi-input block w-full border-none bg-transparent px-3 py-2" x-model="settings.business_description" maxlength="1000" rows="3"></textarea></x-filament::input.wrapper></label>
                </div>
            </x-filament::section>
            <div class="mt-5 grid gap-5 xl:grid-cols-2">
                <x-filament::section icon="heroicon-o-phone"><x-slot name="heading">{{ __('appearance.general.contact') }}</x-slot>
                    <div class="grid gap-4 sm:grid-cols-2">@foreach(['business_phone','business_secondary_phone','business_whatsapp','business_email','business_website'] as $field)<label class="space-y-2"><span class="text-sm font-semibold">{{ __('appearance.fields.'.$field) }}</span><x-filament::input.wrapper><x-filament::input x-model="settings.{{ $field }}" :type="$field === 'business_email' ? 'email' : ($field === 'business_website' ? 'url' : 'text')" dir="ltr" /></x-filament::input.wrapper></label>@endforeach</div>
                </x-filament::section>
                <x-filament::section icon="heroicon-o-map-pin"><x-slot name="heading">{{ __('appearance.general.business') }}</x-slot>
                    <div class="grid gap-4 sm:grid-cols-2">@foreach(['business_country','business_state','business_city','business_postal_code','business_tax_number','business_commercial_number'] as $field)<label class="space-y-2"><span class="text-sm font-semibold">{{ __('appearance.fields.'.$field) }}</span><x-filament::input.wrapper><x-filament::input x-model="settings.{{ $field }}" /></x-filament::input.wrapper></label>@endforeach<label class="space-y-2 sm:col-span-2"><span class="text-sm font-semibold">{{ __('appearance.fields.business_address') }}</span><x-filament::input.wrapper><textarea class="fi-input block w-full border-none bg-transparent px-3 py-2" x-model="settings.business_address" maxlength="1000" rows="3"></textarea></x-filament::input.wrapper></label></div>
                </x-filament::section>
                <x-filament::section icon="heroicon-o-link" class="xl:col-span-2"><x-slot name="heading">{{ __('appearance.general.social') }}</x-slot><div class="grid gap-4 md:grid-cols-3">@foreach(['business_facebook','business_instagram','business_tiktok'] as $field)<label class="space-y-2"><span class="text-sm font-semibold">{{ __('appearance.fields.'.$field) }}</span><x-filament::input.wrapper><x-filament::input type="url" x-model="settings.{{ $field }}" dir="ltr" /></x-filament::input.wrapper></label>@endforeach</div></x-filament::section>
            </div>
            <div class="mt-4 flex justify-end"><x-filament::button type="button" color="gray" wire:click="resetSection('business')">{{ __('appearance.reset_business') }}</x-filament::button></div>
        </section>

        <section x-show="tab === 'branding'" x-cloak>
            <x-filament::section icon="heroicon-o-photo">
                <x-slot name="heading">{{ __('appearance.branding.heading') }}</x-slot>
                <x-slot name="description">{{ __('appearance.branding.description') }}</x-slot>
                <div class="grid gap-4 lg:grid-cols-3">
                    @foreach([
                        ['logo', 'logo_path', 'removeLogo', $logo, $media['logo'], 'image/png,image/jpeg,image/webp'],
                        ['dark_logo', 'dark_logo_path', 'removeDarkLogo', $darkLogo, $media['dark_logo'], 'image/png,image/jpeg,image/webp'],
                        ['favicon', 'favicon_path', 'removeFavicon', $favicon, $media['favicon'], 'image/png,image/x-icon,image/vnd.microsoft.icon,image/jpeg,image/webp'],
                        ['receipt_logo', 'receipt_logo_path', 'removeReceiptLogo', $receiptLogo, $media['receipt_logo'], 'image/png,image/jpeg,image/webp'],
                    ] as [$field, $pathField, $removeField, $upload, $url, $accept])
                        <article class="fox-media-card">
                            <div class="fox-media-preview"><img src="{{ $upload?->temporaryUrl() ?? $url }}" alt="{{ __('appearance.fields.'.$field) }}" /></div>
                            <div><strong>{{ __('appearance.fields.'.$field) }}</strong><p>{{ __('appearance.help.'.$field) }}</p></div>
                            <label class="fox-settings-upload" x-data="{ fileName: @js(__('appearance.choose_file')) }">
                                <span dir="auto" x-text="fileName"></span>
                                <input type="file" wire:model="{{ str($field)->camel() }}" accept="{{ $accept }}" aria-label="{{ __('appearance.choose_file') }}" x-on:change="fileName = $event.target.files.length ? $event.target.files[0].name : @js(__('appearance.choose_file'))" />
                            </label>
                            @if($settings[$pathField] ?? null)
                                <button type="button" class="fox-settings-remove" wire:click="$set('{{ $removeField }}', true)">{{ __('appearance.remove_custom') }}</button>
                            @endif
                            @if($errors->getBag('settings')->has($field))
                                <p class="fox-settings-error">{{ $errors->getBag('settings')->first($field) }}</p>
                            @elseif($errors->has((string) str($field)->camel()))
                                <p class="fox-settings-error">{{ $errors->first((string) str($field)->camel()) }}</p>
                            @endif
                        </article>
                    @endforeach
                </div>
                <label class="mt-4 block max-w-xs space-y-2"><span class="text-sm font-semibold">{{ __('appearance.fields.logo_height') }}</span><x-filament::input.wrapper><x-filament::input type="number" min="24" max="96" x-model.number="settings.logo_height" /></x-filament::input.wrapper></label>
                <div class="mt-4 flex justify-end"><x-filament::button type="button" color="gray" wire:click="resetBranding">{{ __('appearance.reset_branding') }}</x-filament::button></div>
            </x-filament::section>
        </section>

        <section x-show="tab === 'appearance'" x-cloak class="space-y-5">
            <x-filament::section icon="heroicon-o-swatch">
                <x-slot name="heading">{{ __('appearance.presets.heading') }}</x-slot>
                <x-slot name="description">{{ __('appearance.presets.description') }}</x-slot>
                <div class="fox-preset-grid">
                    @foreach($presets as $name => $colors)
                        <button type="button" class="fox-preset-card" :class="{ 'is-active': settings.preset === '{{ $name }}' }" x-on:click="applyPreset('{{ $name }}')">
                            <span class="fox-preset-swatches">
                                @foreach($colors as $color)<i style="background: {{ $color }}"></i>@endforeach
                            </span>
                            <strong>{{ __('appearance.presets.'.$name) }}</strong>
                        </button>
                    @endforeach
                </div>
            </x-filament::section>

            <div class="grid gap-5 xl:grid-cols-[minmax(18rem,.75fr)_minmax(26rem,1.25fr)]">
                <x-filament::section>
                    <x-slot name="heading">{{ __('appearance.custom_colors') }}</x-slot>
                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-1">
                        @foreach(['primary_color', 'sidebar_color', 'topbar_color', 'dashboard_color', 'surface_color'] as $field)
                            <label class="fox-color-field">
                                <span>{{ __('appearance.fields.'.$field) }}</span>
                                <input type="color" x-model="settings.{{ $field }}" />
                                <x-filament::input.wrapper><x-filament::input x-model="settings.{{ $field }}" dir="ltr" pattern="#[0-9A-Fa-f]{6}" required /></x-filament::input.wrapper>
                            </label>
                        @endforeach
                    </div>
                </x-filament::section>

                <x-filament::section>
                    <x-slot name="heading">{{ __('appearance.preview.heading') }}</x-slot>
                    <x-slot name="description">{{ __('appearance.preview.description') }}</x-slot>
                    <div class="mb-3 flex justify-end">
                        <button type="button" class="fox-preview-toggle" x-on:click="previewDark = ! previewDark" x-text="previewDark ? @js(__('appearance.preview.light')) : @js(__('appearance.preview.dark'))"></button>
                    </div>
                    <div class="fox-theme-preview" :class="{ 'is-dark': previewDark }" :style="`--preview-primary:${settings.primary_color};--preview-sidebar:${settings.sidebar_color};--preview-topbar:${settings.topbar_color};--preview-canvas:${settings.dashboard_color};--preview-surface:${settings.surface_color}`">
                        <aside><span class="fox-preview-logo"></span><i></i><i></i><i></i><i></i></aside>
                        <div><header><span></span><b></b></header><main><h3 x-text="settings.application_name"></h3><div class="fox-preview-cards"><article></article><article></article><article></article></div><section></section></main></div>
                    </div>
                </x-filament::section>
            </div>
            <details class="fox-settings-advanced"><summary>{{ __('appearance.advanced_colors') }}</summary><div class="grid gap-4 p-4 md:grid-cols-2 xl:grid-cols-3">@foreach(['primary_hover_color','active_color','border_color','input_background_color','input_border_color','input_hover_color','input_focus_color','input_ring_color','sidebar_text_color','sidebar_hover_color','sidebar_active_color','button_text_color','text_color','muted_text_color','dark_dashboard_color','dark_surface_color','dark_text_color'] as $field)<label class="fox-color-field"><span>{{ __('appearance.fields.'.$field) }}</span><input type="color" x-model="settings.{{ $field }}" x-bind:value="settings.{{ $field }} || '#ffffff'" /><x-filament::input.wrapper><x-filament::input x-model="settings.{{ $field }}" dir="ltr" placeholder="{{ __('appearance.automatic') }}" /></x-filament::input.wrapper></label>@endforeach</div></details>
            <div class="mt-4 flex justify-end"><x-filament::button type="button" color="gray" wire:click="resetSection('dashboard')">{{ __('appearance.reset_section') }}</x-filament::button></div>
        </section>

        <section x-show="tab === 'pos'" x-cloak class="space-y-5">
            <x-filament::section icon="heroicon-o-shopping-cart"><x-slot name="heading">{{ __('appearance.pos.heading') }}</x-slot><x-slot name="description">{{ __('appearance.pos.description') }}</x-slot>
                <label class="flex items-center gap-3"><input type="checkbox" x-model="settings.pos_inherit_theme" /><span class="font-semibold">{{ __('appearance.pos.inherit') }}</span></label>
                <div x-show="!settings.pos_inherit_theme" class="mt-5 space-y-4">
                    <div class="fox-preset-grid">@foreach($presets as $name => $colors)<button type="button" class="fox-preset-card" x-on:click="applyPosPreset('{{ $name }}')"><span class="fox-preset-swatches">@foreach($colors as $color)<i style="background:{{ $color }}"></i>@endforeach</span><strong>{{ __('appearance.presets.'.$name) }}</strong></button>@endforeach</div>
                    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">@foreach(['pos_primary_color','pos_primary_hover_color','pos_active_color','pos_sidebar_color','pos_topbar_color','pos_page_color','pos_surface_color','pos_border_color','pos_input_background_color','pos_input_border_color','pos_input_hover_color','pos_input_focus_color','pos_input_ring_color','pos_text_color','pos_muted_text_color','pos_sidebar_text_color','pos_sidebar_hover_color','pos_sidebar_active_color','pos_button_text_color'] as $field)<label class="fox-color-field"><span>{{ __('appearance.fields.'.$field) }}</span><input type="color" x-model="settings.{{ $field }}" x-bind:value="settings.{{ $field }} || '#ffffff'" /><x-filament::input.wrapper><x-filament::input x-model="settings.{{ $field }}" dir="ltr" placeholder="{{ __('appearance.inherit') }}" /></x-filament::input.wrapper></label>@endforeach</div>
                </div>
            </x-filament::section>
            <x-filament::section><x-slot name="heading">{{ __('appearance.pos.layout') }}</x-slot><div class="grid gap-4 md:grid-cols-3">@foreach(['pos_product_card_size'=>['compact','standard','large'],'pos_product_image_size'=>['small','standard','large'],'pos_grid_density'=>['compact','standard','spacious'],'pos_cart_density'=>['compact','comfortable']] as $field=>$options)<label class="space-y-2"><span class="text-sm font-semibold">{{ __('appearance.fields.'.$field) }}</span><x-filament::input.wrapper><x-filament::input.select x-model="settings.{{ $field }}">@foreach($options as $option)<option value="{{ $option }}">{{ __('appearance.options.'.$option) }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>@endforeach</div><div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">@foreach(['pos_show_product_images','pos_show_sku','pos_show_brand','pos_show_stock','pos_show_variant_details'] as $field)<label class="flex items-center gap-2"><input type="checkbox" x-model="settings.{{ $field }}" /><span>{{ __('appearance.fields.'.$field) }}</span></label>@endforeach</div></x-filament::section>
            <div class="flex justify-end"><x-filament::button type="button" color="gray" wire:click="resetSection('pos')">{{ __('appearance.reset_pos') }}</x-filament::button></div>
        </section>

        <section x-show="tab === 'receipt'" x-cloak class="space-y-5">
            <div class="grid gap-5 xl:grid-cols-[1fr_.8fr]">
                <div class="space-y-5"><x-filament::section icon="heroicon-o-receipt-percent"><x-slot name="heading">{{ __('appearance.receipt.heading') }}</x-slot><div class="grid gap-4 sm:grid-cols-2">@foreach(['receipt_paper_width'=>['58mm','80mm'],'receipt_header_alignment'=>['start','center','end'],'receipt_footer_alignment'=>['start','center','end'],'receipt_spacing'=>['compact','standard'],'receipt_separator'=>['none','solid','dashed']] as $field=>$options)<label class="space-y-2"><span class="text-sm font-semibold">{{ __('appearance.fields.'.$field) }}</span><x-filament::input.wrapper><x-filament::input.select x-model="settings.{{ $field }}">@foreach($options as $option)<option value="{{ $option }}">{{ __('appearance.options.'.$option) }}</option>@endforeach</x-filament::input.select></x-filament::input.wrapper></label>@endforeach<label class="space-y-2"><span>{{ __('appearance.fields.receipt_font_size') }}</span><x-filament::input.wrapper><x-filament::input type="number" min="8" max="14" x-model.number="settings.receipt_font_size" /></x-filament::input.wrapper></label><label class="space-y-2"><span>{{ __('appearance.fields.receipt_logo_size') }}</span><x-filament::input.wrapper><x-filament::input type="number" min="20" max="50" x-model.number="settings.receipt_logo_size" /></x-filament::input.wrapper></label></div></x-filament::section>
                <x-filament::section><x-slot name="heading">{{ __('appearance.receipt.visibility') }}</x-slot><div class="grid gap-2 sm:grid-cols-2">@foreach(['receipt_show_logo','receipt_show_business_name','receipt_show_branch_name','receipt_show_business_address','receipt_show_branch_address','receipt_show_business_phone','receipt_show_branch_phone','receipt_show_secondary_phone','receipt_show_whatsapp','receipt_show_email','receipt_show_website','receipt_show_commercial_number','receipt_show_tax_number','receipt_show_cashier','receipt_show_sku','receipt_show_brand','receipt_show_color','receipt_show_size','receipt_show_variant','receipt_show_quantity_total'] as $field)<label class="flex items-center gap-2"><input type="checkbox" x-model="settings.{{ $field }}" /><span>{{ __('appearance.fields.'.$field) }}</span></label>@endforeach</div></x-filament::section>
                <x-filament::section><x-slot name="heading">{{ __('appearance.receipt.footer') }}</x-slot><div class="grid gap-4">@foreach(['receipt_thank_you_ar','receipt_thank_you_en','receipt_return_policy_ar','receipt_return_policy_en','receipt_footer_text_ar','receipt_footer_text_en'] as $field)<label class="space-y-2"><span class="text-sm font-semibold">{{ __('appearance.fields.'.$field) }}</span><x-filament::input.wrapper><textarea class="fi-input block w-full border-none bg-transparent px-3 py-2" x-model="settings.{{ $field }}" maxlength="1000" rows="2"></textarea></x-filament::input.wrapper></label>@endforeach</div></x-filament::section></div>
                <x-filament::section>
                    <x-slot name="heading">{{ __('appearance.receipt.preview') }}</x-slot>
                    <div
                        class="fox-receipt-preview"
                        :class="{ 'is-compact': settings.receipt_spacing === 'compact' }"
                        :style="`--receipt-preview-width:${settings.receipt_paper_width};--receipt-preview-separator:${settings.receipt_separator};--receipt-preview-align:${settings.receipt_header_alignment};font-size:${settings.receipt_font_size}px`"
                    >
                        <small class="fox-receipt-preview-sample">{{ __('appearance.receipt.sample_data') }}</small>
                        <header :style="`text-align:${settings.receipt_header_alignment}`">
                            <template x-if="settings.receipt_show_logo"><img src="{{ $media['receipt_logo'] }}" alt="" :style="`width:${settings.receipt_logo_size}mm`" /></template>
                            <strong x-show="settings.receipt_show_business_name" x-text="settings.business_name"></strong>
                            <strong x-show="settings.receipt_show_branch_name">{{ __('appearance.receipt.sample_branch') }}</strong>
                            <span x-show="settings.receipt_show_business_address && settings.business_address" x-text="settings.business_address"></span>
                            <span x-show="settings.receipt_show_branch_address">{{ __('appearance.receipt.sample_branch_address') }}</span>
                            <span x-show="settings.receipt_show_business_phone && settings.business_phone" x-text="settings.business_phone"></span>
                            <span x-show="settings.receipt_show_branch_phone">{{ __('appearance.receipt.sample_branch_phone') }}</span>
                            <span x-show="settings.receipt_show_secondary_phone && settings.business_secondary_phone" x-text="settings.business_secondary_phone"></span>
                            <span x-show="settings.receipt_show_whatsapp && settings.business_whatsapp" x-text="settings.business_whatsapp"></span>
                            <span x-show="settings.receipt_show_email && settings.business_email" x-text="settings.business_email"></span>
                            <span x-show="settings.receipt_show_website && settings.business_website" x-text="settings.business_website"></span>
                            <span x-show="settings.receipt_show_commercial_number && settings.business_commercial_number" x-text="settings.business_commercial_number"></span>
                            <span x-show="settings.receipt_show_tax_number && settings.business_tax_number" x-text="settings.business_tax_number"></span>
                        </header>
                        <section class="fox-receipt-preview-meta">
                            <span>{{ __('pos.receipt.invoice') }}</span><b>INV-SAMPLE-001</b>
                            <span>{{ __('pos.receipt.date') }}</span><b>2026-11-26 14:30</b>
                            <template x-if="settings.receipt_show_cashier"><span>{{ __('pos.receipt.cashier') }}</span></template>
                            <template x-if="settings.receipt_show_cashier"><b>{{ __('appearance.receipt.sample_cashier') }}</b></template>
                        </section>
                        <section class="fox-receipt-preview-item">
                            <div><strong>{{ __('appearance.receipt.sample_item') }}</strong><b>250.00</b></div>
                            <small>
                                <span x-show="settings.receipt_show_sku">SKU-001</span>
                                <span x-show="settings.receipt_show_brand">Sample Brand</span>
                                <span x-show="settings.receipt_show_variant">Cotton / Regular</span>
                                <span x-show="settings.receipt_show_color">Blue</span>
                                <span x-show="settings.receipt_show_size">M</span>
                            </small>
                            <span>2 × 125.00</span>
                        </section>
                        <section class="fox-receipt-preview-totals">
                            <div x-show="settings.receipt_show_quantity_total"><span>{{ __('pos.receipt.quantity_total') }}</span><b>2</b></div>
                            <div><span>{{ __('pos.cart.subtotal') }}</span><b>250.00</b></div>
                            <div><span>{{ __('pos.cart.discount') }}</span><b>10.00</b></div>
                            <div><span>{{ __('appearance.receipt.sample_tax') }}</span><b>35.00</b></div>
                            <div><span>{{ __('pos.payment.surcharge') }}</span><b>10.00</b></div>
                            <div class="total"><span>{{ __('appearance.receipt.sample_total') }}</span><b>285.00</b></div>
                        </section>
                        <section class="fox-receipt-preview-payment"><strong>{{ __('pos.receipt.payment_breakdown') }}</strong><span>{{ __('appearance.receipt.sample_payment') }}</span><b>285.00</b></section>
                        <footer :style="`text-align:${settings.receipt_footer_alignment}`">
                            <p x-text="{{ app()->isLocale('ar') ? 'settings.receipt_thank_you_ar' : 'settings.receipt_thank_you_en' }} || @js(__('pos.receipt.thank_you'))"></p>
                            <p x-show="{{ app()->isLocale('ar') ? 'settings.receipt_return_policy_ar' : 'settings.receipt_return_policy_en' }}" x-text="{{ app()->isLocale('ar') ? 'settings.receipt_return_policy_ar' : 'settings.receipt_return_policy_en' }}"></p>
                            <p x-show="{{ app()->isLocale('ar') ? 'settings.receipt_footer_text_ar' : 'settings.receipt_footer_text_en' }}" x-text="{{ app()->isLocale('ar') ? 'settings.receipt_footer_text_ar' : 'settings.receipt_footer_text_en' }}"></p>
                        </footer>
                    </div>
                </x-filament::section>
            </div><div class="flex justify-end"><x-filament::button type="button" color="gray" wire:click="resetSection('receipt')">{{ __('appearance.reset_receipt') }}</x-filament::button></div>
        </section>

        <section x-show="tab === 'login'" x-cloak>
            <x-filament::section icon="heroicon-o-lock-closed">
                <x-slot name="heading">{{ __('appearance.login.heading') }}</x-slot>
                <x-slot name="description">{{ __('appearance.login.description') }}</x-slot>
                <div class="grid gap-5 lg:grid-cols-2">
                    <article class="fox-media-card">
                        <div class="fox-login-preview" x-bind:style="{ '--login-bg-color': settings.login_background_color }" @if($loginBackground?->temporaryUrl() ?? $media['login_background']) style="background-image: url('{{ $loginBackground?->temporaryUrl() ?? $media['login_background'] }}')" @endif>
                            <div><img src="{{ $media['logo'] }}" alt="" /><span></span><span></span><button></button></div>
                        </div>
                        <label class="fox-settings-upload" x-data="{ fileName: @js(__('appearance.choose_file')) }">
                            <span dir="auto" x-text="fileName"></span>
                            <input type="file" wire:model="loginBackground" accept="image/png,image/jpeg,image/webp" aria-label="{{ __('appearance.choose_file') }}" x-on:change="fileName = $event.target.files.length ? $event.target.files[0].name : @js(__('appearance.choose_file'))" />
                        </label>
                        <p class="text-sm text-gray-500">{{ __('appearance.help.login_background') }}</p>
                        @if($settings['login_background_path'] ?? null)
                            <button type="button" class="fox-settings-remove" wire:click="$set('removeLoginBackground', true)">{{ __('appearance.restore_login') }}</button>
                        @endif
                        @if($errors->getBag('settings')->has('login_background'))
                            <p class="fox-settings-error">{{ $errors->getBag('settings')->first('login_background') }}</p>
                        @elseif($errors->has('loginBackground'))
                            <p class="fox-settings-error">{{ $errors->first('loginBackground') }}</p>
                        @endif
                    </article>
                    <label class="fox-color-field self-start">
                        <span>{{ __('appearance.fields.login_background_color') }}</span>
                        <input type="color" x-model="settings.login_background_color" />
                        <x-filament::input.wrapper><x-filament::input x-model="settings.login_background_color" dir="ltr" pattern="#[0-9A-Fa-f]{6}" required /></x-filament::input.wrapper>
                    </label>
                    <div class="grid gap-4">@foreach(['login_card_color','login_primary_color','login_primary_hover_color','login_input_border_color','login_input_focus_color'] as $field)<label class="fox-color-field"><span>{{ __('appearance.fields.'.$field) }}</span><input type="color" x-model="settings.{{ $field }}" x-bind:value="settings.{{ $field }} || '#ffffff'" /><x-filament::input.wrapper><x-filament::input x-model="settings.{{ $field }}" dir="ltr" placeholder="{{ __('appearance.inherit') }}" /></x-filament::input.wrapper></label>@endforeach</div>
                </div>
            </x-filament::section>
            <div class="mt-4 flex justify-end"><x-filament::button type="button" color="gray" wire:click="resetSection('login')">{{ __('appearance.reset_login') }}</x-filament::button></div>
        </section>

        @if($errors->settings->any())
            <ul role="alert" class="fox-settings-error space-y-1">@foreach($errors->settings->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        @endif
        <div class="fox-settings-actions">
            <span wire:loading wire:target="save">{{ __('appearance.saving') }}</span>
            <x-filament::button type="submit" icon="heroicon-o-check" wire:loading.attr="disabled">{{ __('appearance.save') }}</x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
