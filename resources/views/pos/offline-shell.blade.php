<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $branding['application_name'] }}</title>
    <link rel="icon" href="{{ $faviconUrl }}">
    <link rel="stylesheet" href="{{ $stylesheet }}">
    <link rel="stylesheet" href="{{ $posStylesheet }}">
    @include('components.appearance-style', [
        'light' => $appearanceLight,
        'dark' => $appearanceDark,
        'posLight' => $posAppearanceLight,
        'posDark' => $posAppearanceDark,
        'loginBackgroundColor' => $branding['login_background_color'],
        'loginBackgroundUrl' => null,
        'loginCardColor' => null,
        'loginPrimaryColor' => null,
        'loginPrimaryHoverColor' => null,
        'loginInputBorderColor' => null,
        'loginInputFocusColor' => null,
    ])
    <script type="module" src="{{ $script }}"></script>
</head>
<body class="fi-body">
    <main hidden class="fi-main fox-pos-terminal" data-pos-offline-shell data-pos-terminal
        data-pos-card-size="{{ $branding['pos']['product_card_size'] }}"
        data-pos-image-size="{{ $branding['pos']['product_image_size'] }}"
        data-pos-grid-density="{{ $branding['pos']['grid_density'] }}"
        data-pos-cart-density="{{ $branding['pos']['cart_density'] }}"
        data-pos-show-images="{{ (int) $branding['pos']['show_product_images'] }}"
        data-pos-show-sku="{{ (int) $branding['pos']['show_sku'] }}"
        data-pos-show-brand="{{ (int) $branding['pos']['show_brand'] }}"
        data-pos-show-stock="{{ (int) $branding['pos']['show_stock'] }}"
        data-pos-show-variants="{{ (int) $branding['pos']['show_variant_details'] }}"
        data-pos-presentation="{{ json_encode([
            'business' => $branding['business'],
            'receipt' => $branding['receipt'],
            'receipt_logo_url' => $branding['receipt']['show_logo'] ? $receiptLogoUrl : null,
            'branch' => [
                'name' => $presentation['branch_name'] ?? null,
                'address' => $presentation['branch_address'] ?? null,
                'phone' => $presentation['branch_phone'] ?? null,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}"
        lang="{{ app()->getLocale() }}" dir="{{ app()->isLocale('ar') ? 'rtl' : 'ltr' }}">
        @include('pos.terminal-header', [
            'presentation' => $presentation,
            'canViewShifts' => $presentation['can_view_shifts'] ?? false,
            'administrationUrl' => $presentation['administration_url'] ?? null,
            'initiallyOffline' => true,
            'branding' => [...$branding, 'logo_url' => $logoUrl, 'receipt_logo_url' => $receiptLogoUrl],
        ])
        @include('pos.shell-status')
        @include('pos.terminal-navigation', ['returnsOffline' => true])
        <section
            class="fox-pos-local-terminal"
            data-pos-local
            data-pos-context="{{ $context ?? '' }}"
            data-pos-offline-shell
            data-pos-scope="{{ json_encode($scope, JSON_THROW_ON_ERROR) }}"
            data-pos-device-code="{{ $presentation['device_code'] ?? '' }}"
            data-pos-local-labels="{{ json_encode(__('pos.offline'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) }}"
            aria-label="{{ __('pos.offline.title') }}"
        ></section>
        <div data-pos-returns-host></div>
    </main>
</body>
</html>
