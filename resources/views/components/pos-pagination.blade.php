@props([
    'page',
    'lastPage',
    'total',
    'perPage' => 10,
    'pageAction' => null,
    'previousAction' => null,
    'nextAction' => null,
    'property' => null,
    'ariaLabel',
])

@if ($lastPage > 1)
    @php
        $from = (($page - 1) * $perPage) + 1;
        $to = min($total, $page * $perPage);
        $pages = collect(range(1, $lastPage))
            ->filter(fn (int $candidate): bool => $candidate === 1 || $candidate === $lastPage || abs($candidate - $page) <= 1)
            ->values();
    @endphp
    <div class="fox-pos-pagination-wrap" data-pos-pagination-scroll-trigger>
        <p class="fox-pos-pagination-summary">{{ __('pos.pagination.range', ['from' => $from, 'to' => $to, 'total' => $total]) }}</p>
        <nav class="fox-pos-pagination" aria-label="{{ $ariaLabel }}">
            <button class="fox-pos-pagination-nav" type="button" wire:click="{{ $property ? '$set(\''.$property.'\', '.max(1, $page - 1).')' : $previousAction }}" @disabled($page <= 1) aria-label="{{ __('pos.pagination.previous') }}">
                <span class="fox-pos-pagination-icon" aria-hidden="true">‹</span>
                <span class="fox-pos-pagination-label">{{ __('pos.pagination.previous') }}</span>
            </button>
            @foreach ($pages as $index => $paginationPage)
                @if ($index > 0 && $paginationPage - $pages[$index - 1] > 1)
                    <span class="fox-pos-pagination-ellipsis" aria-hidden="true">…</span>
                @endif
                <button type="button" wire:click="{{ $property ? '$set(\''.$property.'\', '.$paginationPage.')' : $pageAction.'('.$paginationPage.')' }}" @class(['is-selected' => $paginationPage === $page]) aria-current="{{ $paginationPage === $page ? 'page' : 'false' }}">{{ $paginationPage }}</button>
            @endforeach
            <button class="fox-pos-pagination-nav" type="button" wire:click="{{ $property ? '$set(\''.$property.'\', '.min($lastPage, $page + 1).')' : $nextAction }}" @disabled($page >= $lastPage) aria-label="{{ __('pos.pagination.next') }}">
                <span class="fox-pos-pagination-label">{{ __('pos.pagination.next') }}</span>
                <span class="fox-pos-pagination-icon" aria-hidden="true">›</span>
            </button>
        </nav>
    </div>
@endif

@once
    <script>
        document.addEventListener('livewire:init', () => {
            Livewire.hook('morph.updated', ({ el }) => {
                const trigger = el.querySelector?.('[data-pos-pagination-scroll-trigger]');
                const target = trigger?.closest('[data-pos-pagination-scroll-target]');
                if (trigger && target) requestAnimationFrame(() => target.scrollIntoView({ behavior: 'smooth', block: 'start' }));
            });
        }, { once: true });
    </script>
@endonce
