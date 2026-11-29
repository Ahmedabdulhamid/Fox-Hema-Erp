<span class="fox-record-meta">
    @if (filled($reference))
        <span class="fox-record-meta-item">
            <span>{{ __('admin_ui.reference') }}</span>
            <bdi>{{ $reference }}</bdi>
        </span>
    @endif

    @if ($status !== null)
        <span class="fox-record-status is-{{ $status['tone'] }}">
            <span aria-hidden="true"></span>
            {{ $status['label'] }}
        </span>
    @endif

    @if (filled($updatedAt))
        <span class="fox-record-meta-item">
            <span>{{ __('admin_ui.updated') }}</span>
            <bdi>{{ $updatedAt }}</bdi>
        </span>
    @endif
</span>
