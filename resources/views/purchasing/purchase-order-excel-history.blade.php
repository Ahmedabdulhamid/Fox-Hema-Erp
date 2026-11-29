<div class="space-y-3">
    @forelse ($operations as $operation)
        <div class="rounded-lg border p-3">
            <div>{{ ucfirst($operation->type) }} — {{ ucfirst(str_replace('_', ' ', $operation->status)) }}</div>
            <div class="text-sm text-gray-500">{{ $operation->successful_orders }} succeeded / {{ $operation->failed_orders }} failed</div>
            @if ($operation->type === 'export' && $operation->status === 'completed')
                <a class="text-primary-600" href="{{ route('purchase-orders.excel.download', ['kind' => 'export', 'uuid' => $operation->uuid]) }}">{{ __('Download') }}</a>
            @endif
        </div>
    @empty
        <div>{{ __('No operations yet.') }}</div>
    @endforelse
</div>
