<section class="fox-bulk-confirmation">
    <div class="fox-bulk-confirmation-warning" aria-hidden="true">
        <x-filament::icon icon="heroicon-o-exclamation-triangle" />
    </div>
    <p>{{ __('inventory.bulk.confirm_description') }}</p>
    <dl>
        <div>
            <dt>{{ __('inventory.bulk.product') }}</dt>
            <dd>{{ $product->name }}</dd>
        </div>
        <div>
            <dt>{{ __('inventory.bulk.location') }}</dt>
            <dd>{{ $locationName }}</dd>
        </div>
        <div>
            <dt>{{ __('inventory.bulk.changed_variants') }}</dt>
            <dd><bdi>{{ \Illuminate\Support\Number::format($changedVariants) }}</bdi></dd>
        </div>
        <div>
            <dt>{{ __('inventory.bulk.total_current') }}</dt>
            <dd><bdi>{{ $current }}</bdi></dd>
        </div>
        <div>
            <dt>{{ __('inventory.bulk.total_physical') }}</dt>
            <dd><bdi>{{ $physical }}</bdi></dd>
        </div>
        <div>
            <dt>{{ __('inventory.bulk.total_difference') }}</dt>
            <dd @class([
                'fox-bulk-positive' => str_starts_with($difference, '+'),
                'fox-bulk-negative' => str_starts_with($difference, '-'),
            ])><bdi>{{ $difference }}</bdi></dd>
        </div>
    </dl>
</section>
