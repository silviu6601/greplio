@php
    $statusKey = $prefix === 'near' ? 'near_status' : 'market_status';
    $foundKey = $prefix === 'near' ? 'near_found' : 'market_found';
    $positionKey = $prefix === 'near' ? 'near_position' : 'market_position';
    $labelKey = $prefix === 'near' ? 'near_origin_label' : 'market_origin_label';
    $trendKey = $prefix === 'near' ? 'near_trend' : 'market_trend';
    $status = $cell[$statusKey] ?? null;
    $found = $cell[$foundKey] ?? null;
    $position = $cell[$positionKey] ?? null;
    $label = $cell[$labelKey] ?? null;
    $trend = $cell[$trendKey] ?? \App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService::TREND_INSUFFICIENT_HISTORY;
@endphp
<div>
    @if ($status === null)
        <span class="text-gray-400">{{ __('Not measured yet') }}</span>
    @elseif (! in_array($status, [\App\Models\LocationVisibilitySnapshot::STATUS_SUCCESS, \App\Models\LocationVisibilitySnapshot::STATUS_EMPTY], true))
        <span class="inline-flex rounded-full bg-red-50 px-2.5 py-0.5 text-xs font-medium text-red-700 dark:bg-red-500/10 dark:text-red-300">
            {{ __('Measurement failed') }}
        </span>
    @elseif ($found === true && $position !== null)
        <span class="font-semibold text-gray-950 dark:text-white">#{{ $position }}</span>
        @if ($label)
            <p class="mt-0.5 text-xs text-gray-400">{{ $label }}</p>
        @endif
    @else
        <span class="inline-flex rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-300">
            {{ __('Not seen in sampled results') }}
        </span>
    @endif
    @if ($status !== null && in_array($status, [\App\Models\LocationVisibilitySnapshot::STATUS_SUCCESS, \App\Models\LocationVisibilitySnapshot::STATUS_EMPTY], true))
        <p class="mt-0.5 text-xs text-gray-400">
            @if ($trend === \App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService::TREND_UP)
                ▲ {{ __('Up') }}
            @elseif ($trend === \App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService::TREND_DOWN)
                ▼ {{ __('Down') }}
            @elseif ($trend === \App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService::TREND_UNCHANGED)
                = {{ __('Unchanged') }}
            @else
                {{ __('Not enough history') }}
            @endif
        </p>
    @endif
</div>
