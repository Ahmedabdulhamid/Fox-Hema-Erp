@php
    $routeName = request()->route()?->getName() ?? '';
    $path = request()->path();
    $styles = [];

    if (in_array($routeName, ['filament.admin.pages.pos-terminal', 'filament.admin.pages.pos-stock-explorer'], true)) {
        $styles[] = 'resources/css/filament/admin/pos-terminal.css';
    }

    if (str_starts_with($routeName, 'filament.admin.resources.products.')
        || str_starts_with($routeName, 'filament.admin.resources.brands.')
        || str_starts_with($routeName, 'filament.admin.resources.categories.')
        || str_starts_with($routeName, 'filament.admin.resources.colors.')
        || str_starts_with($routeName, 'filament.admin.resources.sizes.')) {
        $styles[] = 'resources/css/filament/admin/modules/catalog.css';
    }

    if (str_contains($routeName, '.sales-')
        || str_contains($routeName, '.purchase-')
        || str_contains($routeName, '.vendor-')
        || str_contains($routeName, '.customer-')
        || str_contains($routeName, '.payment-')
        || str_contains($routeName, '.treasury-')
        || str_contains($routeName, '.discounts.')
        || str_contains($routeName, '.taxes.')
        || str_starts_with($path, 'admin/treasury')) {
        $styles[] = 'resources/css/filament/admin/modules/commerce.css';
    }

    if (str_contains($routeName, '.inventory-')
        || str_contains($routeName, '.stock-')
        || str_contains($routeName, '.quarantine-')
        || str_contains($routeName, '.size-allocations.')) {
        $styles[] = 'resources/css/filament/admin/modules/inventory.css';
    }

    if (str_starts_with($path, 'admin/reporting/')) {
        $styles[] = 'resources/css/filament/admin/modules/reporting.css';
    }
@endphp

@foreach (array_unique($styles) as $style)
    @if ($style === 'resources/css/filament/admin/pos-terminal.css')
        <link rel="stylesheet" href="{{ \Illuminate\Support\Facades\Vite::asset($style) }}" data-pos-terminal-styles>
    @else
        @vite($style)
    @endif
@endforeach

@if ($routeName === 'filament.admin.pages.pos-terminal')
    <style>
        [x-cloak] { display: none !important; }
        [data-pos-terminal][data-pos-boot-state="loading"] > :not([data-pos-loading-overlay]),
        [data-pos-terminal][data-pos-boot-state="failed"] > :not([data-pos-loading-overlay]) { visibility: hidden !important; }
        [data-pos-loading-overlay] { position: fixed; inset: 0; z-index: 2147483647; display: grid; place-items: center; padding: 1.5rem; background: #071526; color: #f8fafc; font-family: Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; text-align: center; }
        [data-pos-loading-card] { display: grid; justify-items: center; gap: 1.15rem; width: min(100%, 25rem); padding: 2rem; border: 1px solid rgb(148 163 184 / 18%); border-radius: 1.25rem; background: rgb(15 35 57 / 88%); box-shadow: 0 1.5rem 4rem rgb(0 0 0 / 28%); }
        [data-pos-loading-logo] { width: min(13rem, 68vw); height: auto; }
        [data-pos-loading-spinner] { width: 2.25rem; height: 2.25rem; border: 3px solid rgb(197 210 229 / 24%); border-block-start-color: #13b8a6; border-radius: 50%; animation: pos-boot-spin .8s linear infinite; }
        [data-pos-loading-message] { margin: 0; color: #e2e8f0; font-size: .95rem; font-weight: 650; line-height: 1.7; }
        [data-pos-loading-retry] { min-height: 2.75rem; padding: .6rem 1.15rem; border: 0; border-radius: .7rem; background: #13b8a6; color: #041b20; font: inherit; font-weight: 750; cursor: pointer; }
        [data-pos-terminal][data-pos-boot-state="failed"] [data-pos-loading-spinner] { display: none; }
        [data-pos-terminal][data-pos-boot-state="ready"] > [data-pos-loading-overlay] { display: none !important; }
        @keyframes pos-boot-spin { to { transform: rotate(1turn); } }
        @media (prefers-reduced-motion: reduce) { [data-pos-loading-spinner] { animation-duration: 1.6s; } }
    </style>
    <script>
        (() => {
            const stylesheet = document.querySelector('[data-pos-terminal-styles]');
            let stylesReady = Boolean(stylesheet?.sheet);
            let clientReady = false;
            let failed = false;

            const terminal = () => document.querySelector('[data-pos-terminal][data-pos-boot-state]');
            const finish = (root = terminal()) => {
                if (failed || !stylesReady || !clientReady) return;
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    if (root) root.dataset.posBootState = 'ready';
                }));
            };
            const fail = () => {
                const root = terminal();
                if (!root || root.dataset.posBootState === 'ready') return;
                failed = true;
                root.dataset.posBootState = 'failed';
                root.querySelector('[data-pos-loading-message]').textContent = root.dataset.posBootFailure;
                root.querySelector('[data-pos-loading-retry]').hidden = false;
            };

            stylesheet?.addEventListener('load', () => { stylesReady = true; finish(); }, { once: true });
            stylesheet?.addEventListener('error', fail, { once: true });
            document.addEventListener('pos-terminal:client-ready', ({ detail }) => {
                clientReady = true;
                finish(detail?.root);
            });
            window.setTimeout(fail, 15000);
        })();
    </script>
@endif
