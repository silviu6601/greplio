<x-filament-widgets::widget>
    @php
        $data = $this->dashboardData();
        $metadata = $data['metadata'];
        $attentionItems = $data['what_needs_attention'];
        $activityItems = $data['recent_activity'];
        $activity = $data['review_activity_over_time'];
        $locations = $data['locations'];
        $chartWidth = 520;
        $chartHeight = 180;
        $plotLeft = 36;
        $plotRight = 16;
        $plotTop = 14;
        $plotBottom = 30;
        $plotWidth = $chartWidth - $plotLeft - $plotRight;
        $plotHeight = $chartHeight - $plotTop - $plotBottom;
        $activityMax = max(collect($activity)->pluck('review_count')->all() ?: [0]);
        $xFor = fn (int $index, int $count): float => $plotLeft + ($count <= 1 ? $plotWidth / 2 : ($index / max(1, $count - 1)) * $plotWidth);
        $yFor = fn (int $value, int $max): float => $plotTop + (($max - $value) / max(1, $max)) * $plotHeight;
        $activityPoints = collect($activity)
            ->map(fn (array $row, int $index): string => round($xFor($index, count($activity)), 2).','.round($yFor((int) $row['review_count'], max(1, $activityMax)), 2))
            ->implode(' ');
        $activityAreaPoints = $metadata['enough_trend_data'] && $activityMax > 0
            ? $plotLeft.','.($chartHeight - $plotBottom).' '.$activityPoints.' '.($chartWidth - $plotRight).','.($chartHeight - $plotBottom)
            : '';
        $profileLocationRows = collect($locations)->filter(fn (array $location): bool => $location['profile_review_count'] !== null && (int) $location['profile_review_count'] > 0);
        $locationChartRows = $profileLocationRows
            ->take(6)
            ->values();
        $locationChartMax = max($locationChartRows->map(fn (array $location): int => (int) $location['profile_review_count'])->all() ?: [0]);
        $barChartWidth = 520;
        $barRowHeight = 34;
        $barChartHeight = max(110, ($locationChartRows->count() * $barRowHeight) + 42);
        $barPlotLeft = 170;
        $barPlotRight = 42;
        $barPlotTop = 18;
        $barPlotWidth = $barChartWidth - $barPlotLeft - $barPlotRight;
    @endphp

    <x-filament::section>
        <div class="space-y-6" data-main-dashboard-attention>
            <div>
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Visual snapshot') }}</p>
                <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Review momentum and location volume') }}</h2>
            </div>

            <div class="grid gap-6 lg:grid-cols-2" data-main-dashboard-charts data-main-dashboard-chart-count="2">
                <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-800" data-main-dashboard-chart="review-activity-line" data-chart-type="line">
                    <div>
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Review activity over time') }}</h2>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('New reviews by day from synced review activity.') }}</p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: From synced review activity') }}</p>
                    </div>

                    @if ($metadata['enough_trend_data'] && $activityMax > 0)
                        <div class="mt-4" data-chart-scroll="none">
                            <svg class="h-auto w-full rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Review activity over time') }}" preserveAspectRatio="xMidYMid meet">
                                @foreach ([0, $activityMax] as $tick)
                                    @php $tickY = $yFor((int) $tick, max(1, $activityMax)); @endphp
                                    <line x1="{{ $plotLeft }}" y1="{{ $tickY }}" x2="{{ $chartWidth - $plotRight }}" y2="{{ $tickY }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                                    <text x="10" y="{{ $tickY + 4 }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $tick }}</text>
                                @endforeach
                                <polygon fill="#0f766e" fill-opacity="0.12" points="{{ $activityAreaPoints }}" />
                                <polyline fill="none" stroke="#0f766e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $activityPoints }}" />
                                @foreach ($activity as $index => $row)
                                    <circle cx="{{ $xFor($index, count($activity)) }}" cy="{{ $yFor((int) $row['review_count'], max(1, $activityMax)) }}" r="3" fill="#0f766e">
                                        <title>{{ $row['label'] }}: {{ __('new reviews') }} {{ $row['review_count'] }}</title>
                                    </circle>
                                @endforeach
                                @foreach ($activity as $index => $row)
                                    @if ($loop->first || $loop->last)
                                        <text x="{{ $xFor($index, count($activity)) }}" y="{{ $chartHeight - 10 }}" text-anchor="{{ $loop->first ? 'start' : 'end' }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $row['label'] }}</text>
                                    @endif
                                @endforeach
                            </svg>
                        </div>
                    @else
                        <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                            {{ __('Trends appear after Greplio has multiple days of synced reviews.') }}
                        </p>
                    @endif
                </div>

                <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-800" data-main-dashboard-chart="reviews-by-location-bar" data-chart-type="bar">
                    <div>
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                            {{ __('Reviews by location') }}
                        </h2>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Google total reviews by location from profile snapshots.') }}
                        </p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('Source: From latest Business Profile sync') }}
                        </p>
                    </div>

                    @if ($locationChartRows->isNotEmpty() && $locationChartMax > 0)
                        <div class="mt-4" data-chart-scroll="none">
                            <svg class="h-auto w-full rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $barChartWidth }} {{ $barChartHeight }}" role="img" aria-label="{{ __('Reviews by location') }}" preserveAspectRatio="xMidYMid meet">
                                @foreach ([0, $locationChartMax] as $tick)
                                    @php $tickX = $barPlotLeft + (($tick / max(1, $locationChartMax)) * $barPlotWidth); @endphp
                                    <line x1="{{ $tickX }}" y1="{{ $barPlotTop }}" x2="{{ $tickX }}" y2="{{ $barChartHeight - 24 }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                                    <text x="{{ $tickX }}" y="{{ $barChartHeight - 8 }}" text-anchor="{{ $tick === 0 ? 'start' : 'end' }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $tick }}</text>
                                @endforeach
                            @foreach ($locationChartRows as $location)
                                @php
                                    $value = (int) $location['profile_review_count'];
                                    $barY = $barPlotTop + ($loop->index * $barRowHeight);
                                    $barWidth = max(6, ($value / max(1, $locationChartMax)) * $barPlotWidth);
                                @endphp
                                <text x="12" y="{{ $barY + 17 }}" font-size="12" fill="currentColor" class="text-gray-700 dark:text-gray-200">{{ str($location['location'])->limit(24) }}</text>
                                <rect x="{{ $barPlotLeft }}" y="{{ $barY + 5 }}" width="{{ $barWidth }}" height="16" rx="3" fill="#0f766e">
                                    <title>{{ $location['location'] }}: {{ $value }} {{ __('Google reviews') }}</title>
                                </rect>
                                <text x="{{ min($barChartWidth - 10, $barPlotLeft + $barWidth + 8) }}" y="{{ $barY + 18 }}" font-size="12" fill="currentColor" class="text-gray-600 dark:text-gray-300">{{ $value }}</text>
                            @endforeach
                            </svg>
                        </div>
                    @else
                        <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                            {{ __('Location comparisons appear after Business Profile sync completes.') }}
                        </p>
                    @endif
                </div>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
            <div>
                <div>
                    <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Next action') }}</p>
                    <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Action queue') }}</h2>
                </div>
                <div class="mt-4 space-y-2">
                    @forelse ($attentionItems as $item)
                        <div class="flex items-center justify-between gap-3 rounded-md border border-gray-200 px-3 py-2 dark:border-gray-800">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['source'] }}</p>
                            </div>
                            <span class="text-lg font-semibold text-gray-950 dark:text-white">{{ $item['value'] }}</span>
                        </div>
                    @empty
                        <p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                            {{ __('No open risk alerts. Greplio will flag reviews that may need attention.') }}
                        </p>
                    @endforelse
                </div>
            </div>

            <div>
                <div>
                    <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Recent activity') }}</p>
                    <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Monitoring updates') }}</h2>
                </div>
                <div class="mt-4 space-y-2">
                    @forelse ($activityItems as $item)
                        <div class="rounded-md border border-gray-200 px-3 py-2 dark:border-gray-800">
                            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $item['source'] }} · {{ \Illuminate\Support\Carbon::parse($item['happened_at'])->diffForHumans() }}
                            </p>
                        </div>
                    @empty
                        <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                            {{ __('Greplio is starting monitoring. Recent activity appears after syncs, reviews, drafts, alerts, suggestions, or tasks are created.') }}
                        </p>
                    @endforelse
                </div>
            </div>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
