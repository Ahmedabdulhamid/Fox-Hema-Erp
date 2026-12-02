<x-filament-widgets::widget>
    <section class="fox-dashboard-hero">
        <div class="relative z-10 max-w-3xl">
            <p class="fox-dashboard-eyebrow">Fox &amp; Hema POS · {{ __('Smart Retail Management') }}</p>
            <h1 class="fox-dashboard-title">{{ __('Welcome back, :name 👋', ['name' => auth()->user()->name]) }}</h1>
            <p class="fox-dashboard-copy">{{ __('role_templates.dashboard.description') }}</p>
            <div class="fox-dashboard-meta">
                <span class="fox-dashboard-pill">
                    <x-filament::icon icon="heroicon-m-map-pin" class="h-4 w-4 text-primary-600" />
                    {{ $this->currentLocationName() }}
                </span>
                <span class="fox-dashboard-pill">
                    <x-filament::icon icon="heroicon-m-calendar-days" class="h-4 w-4 text-primary-600" />
                    {{ now()->translatedFormat('l، j M Y') }}
                </span>
            </div>
            @php($landingLinks = $this->landingLinks())
            @if ($landingLinks !== [])
                <nav class="mt-5 flex flex-wrap gap-2" aria-label="{{ __('role_templates.dashboard.quick_links') }}">
                    @foreach ($landingLinks as $link)
                        <a href="{{ $link['url'] }}" class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm font-semibold text-primary-700 shadow-sm transition hover:bg-primary-50 dark:bg-white/10 dark:text-white dark:hover:bg-white/15">
                            <x-filament::icon icon="heroicon-m-arrow-top-right-on-square" class="h-4 w-4" />
                            {{ $link['label'] }}
                        </a>
                    @endforeach
                </nav>
            @endif
        </div>
    </section>
</x-filament-widgets::widget>
