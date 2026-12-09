@php
    $labels = ['revenue' => 'Net sales revenue', 'cost' => 'Cost', 'profit' => 'Gross profit', 'margin' => 'Gross margin %', 'markup' => 'Markup %'];
@endphp
@if ($compact ?? false)
    <div class="fox-profitability-summary fox-profitability-summary--compact">
        <p>{{ __(($estimated ?? true) ? 'Estimated profitability' : 'Actual profitability') }}</p>
        <div class="fox-profitability-metrics">
            @foreach ($labels as $key => $label)
                <div class="fox-profitability-metric">
                    <span>{{ __($label) }}</span>
                    <strong class="tabular-nums">
                        @if (($profitability[$key] ?? null) === null)
                            {{ __('N/A') }}
                        @elseif (in_array($key, ['margin', 'markup']))
                            {{ \App\Models\PercentageFormatter::format($profitability[$key]) }}
                        @else
                            {{ \App\Models\MoneyFormatter::format($profitability[$key]) }}
                        @endif
                    </strong>
                </div>
            @endforeach
        </div>
        @isset($source)
            <span class="fox-profitability-source">{{ __('Cost basis') }}: {{ $source }}</span>
        @endisset
    </div>
@else
    <div class="space-y-2">
        <p class="text-sm font-semibold">{{ __(($estimated ?? true) ? 'Estimated profitability' : 'Actual profitability') }}</p>
        @foreach ($labels as $key => $label)
            <div class="flex justify-between gap-4 text-sm">
                <span>{{ __($label) }}</span>
                <span class="font-medium tabular-nums">
                    @if (($profitability[$key] ?? null) === null)
                        {{ __('N/A') }}
                    @elseif (in_array($key, ['margin', 'markup']))
                        {{ \App\Models\PercentageFormatter::format($profitability[$key]) }}
                    @else
                        {{ \App\Models\MoneyFormatter::format($profitability[$key]) }}
                    @endif
                </span>
            </div>
        @endforeach
        @isset($source)
            <p class="text-xs text-gray-500">{{ __('Cost basis') }}: {{ $source }}</p>
        @endisset
    </div>
@endif
