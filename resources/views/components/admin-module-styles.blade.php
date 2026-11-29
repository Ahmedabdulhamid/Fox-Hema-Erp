@php
    $routeName = request()->route()?->getName() ?? '';
    $path = request()->path();
    $styles = [];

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
    @vite($style)
@endforeach
