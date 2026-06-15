<x-filament-panels::page>
    @php
        $data = $this->commandCenterData();
        $stats = $data['stats'];
        $metadata = $data['metadata'];
        $activity = $data['review_activity_over_time'];
        $growthSummary = collect($data['growth_summary']);
        $locations = $data['locations'];
        $ratingDistribution = $data['rating_distribution'];
        $funnel = collect($data['growth_funnel']);
        $profileHealth = $data['profile_health'];
        $lastSynced = $metadata['last_profile_sync_at'] ?: $metadata['last_review_sync_at'];
        $chartWidth = 720;
        $chartHeight = 220;
        $plotLeft = 44;
        $plotRight = 20;
        $plotTop = 18;
        $plotBottom = 34;
        $plotWidth = $chartWidth - $plotLeft - $plotRight;
        $plotHeight = $chartHeight - $plotTop - $plotBottom;
        $activityMax = max(collect($activity)->pluck('review_count')->all() ?: [0]);
        $xFor = fn (int $index, int $count): float => $plotLeft + ($count <= 1 ? $plotWidth / 2 : ($index / max(1, $count - 1)) * $plotWidth);
        $yFor = fn (int $value, int $max): float => $plotTop + (($max - $value) / max(1, $max)) * $plotHeight;
        $activityPoints = collect($activity)->map(fn (array $row, int $index): string => round($xFor($index, count($activity)), 2).','.round($yFor((int) $row['review_count'], max(1, $activityMax)), 2))->implode(' ');
        $activityAreaPoints = $metadata['enough_trend_data'] && $activityMax > 0 ? $plotLeft.','.($chartHeight - $plotBottom).' '.$activityPoints.' '.($chartWidth - $plotRight).','.($chartHeight - $plotBottom) : '';
        $ratingDistributionTotal = array_sum($ratingDistribution);
        $ratingDistributionRows = collect($ratingDistribution)->filter(fn (int $count): bool => $count > 0);
        $ratingDistributionColors = [1 => '#dc2626', 2 => '#f97316', 3 => '#eab308', 4 => '#14b8a6', 5 => '#0f766e'];
        $donutCircumference = 263.89;
        $availableFunnel = $funnel->filter(fn (array $stage): bool => (bool) $stage['available'])->values();
        $maxAvailableFunnel = max($availableFunnel->pluck('value')->filter()->all() ?: [0]);
        $locationChartRows = collect($locations)
            ->filter(fn (array $location): bool => $location['profile_review_count'] !== null && (int) $location['profile_review_count'] > 0)
            ->take(10)
            ->values();
        $largestProfileReviews = max($locationChartRows->pluck('profile_review_count')->filter()->all() ?: [0]);
        $locationChartWidth = 720;
        $locationRowHeight = 34;
        $locationChartHeight = max(120, ($locationChartRows->count() * $locationRowHeight) + 42);
        $locationPlotLeft = 190;
        $locationPlotRight = 54;
        $locationPlotTop = 18;
        $locationPlotWidth = $locationChartWidth - $locationPlotLeft - $locationPlotRight;
        $routes = [
            'reviews' => \App\Filament\Dashboard\Resources\Reviews\ReviewResource::getUrl('index'),
            'risk_alerts' => \App\Filament\Dashboard\Resources\ReviewRiskAlerts\ReviewRiskAlertResource::getUrl('index'),
            'tasks' => \App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource::getUrl('index'),
            'qr_assets' => \App\Filament\Dashboard\Resources\ReviewRequestAssets\ReviewRequestAssetResource::getUrl('index'),
            'seo_suggestions' => \App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource::getUrl('index'),
            'business_profiles' => \App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource::getUrl('index'),
        ];
        $kpiCards = [
            ['label' => __('Reputation Score'), 'value' => $stats['reputation_score'] === null ? __('Waiting for enough data') : $stats['reputation_score'].' / 100', 'subtitle' => __('Weighted rating, growth, replies, risks, tasks, and profile health.'), 'source' => __('Stored Greplio metrics')],
            ['label' => __('Google rating'), 'value' => $stats['google_rating'] === null ? __('Waiting for Business Profile sync') : number_format((float) $stats['google_rating'], 2), 'subtitle' => __('From latest Business Profile sync.'), 'source' => __('Business Profile snapshot')],
            ['label' => __('Google total reviews'), 'value' => $metadata['data_source'] === 'no_data' ? __('Waiting for sync') : number_format((int) $stats['google_total_reviews']), 'subtitle' => __('Official total across selected locations.'), 'source' => __('Business Profile snapshot')],
            ['label' => __('New reviews'), 'value' => $stats['new_reviews_current_period'], 'subtitle' => $stats['new_review_change_percent'] === null ? __('Selected period') : (($stats['new_review_change_percent'] >= 0 ? '+' : '').$stats['new_review_change_percent'].'% '.__('vs previous period')), 'source' => __('Synced reviews')],
            ['label' => __('Risk alerts'), 'value' => $stats['open_risk_alerts'], 'subtitle' => __(':count urgent/high-risk', ['count' => $stats['urgent_risk_alerts']]), 'source' => __('Synced review analysis')],
            ['label' => __('Unanswered reviews'), 'value' => $stats['unanswered_reviews'], 'subtitle' => __('Needs owner response'), 'source' => __('Synced reviews')],
            ['label' => __('QR / review link scans'), 'value' => __('Not tracked yet'), 'subtitle' => __('QR scan tracking appears after QR assets are used.'), 'source' => __('QR assets')],
            ['label' => __('Staff tasks'), 'value' => $stats['open_staff_tasks'].' '.__('open'), 'subtitle' => $stats['task_completion_rate'] === null ? __(':count overdue', ['count' => $stats['overdue_tasks']]) : $stats['task_completion_rate'].'% '.__('completed'), 'source' => __('Staff tasks')],
        ];
    @endphp

    <div class="space-y-6" data-reputation-command-center>
        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-dashboard-header-filters>
            <div class="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between">
                <div>
                    <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Dashboard') }}</p>
                    <h1 class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ __('Reputation Command Center') }}</h1>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('Track reviews, risks, location health, QR growth, tasks, and recommended actions.') }}</p>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $lastSynced ? __('Last synced: :time', ['time' => \Illuminate\Support\Carbon::parse($lastSynced)->diffForHumans()]) : __('Waiting for first sync') }}</p>
                </div>
                <div class="grid gap-2 sm:grid-cols-4">
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="location_id" aria-label="{{ __('Location') }}">
                            <option value="">{{ __('All locations') }}</option>
                            @foreach ($this->locationOptions() as $locationId => $locationName)
                                <option value="{{ $locationId }}">{{ $locationName }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="period" aria-label="{{ __('Date range') }}">
                            <option value="24_hours">{{ __('24h') }}</option>
                            <option value="7_days">{{ __('7 days') }}</option>
                            <option value="31_days">{{ __('31 days') }}</option>
                            <option value="90_days">{{ __('90 days') }}</option>
                            <option value="custom">{{ __('Custom') }}</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="date_from" aria-label="{{ __('From') }}" /></x-filament::input.wrapper>
                    <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="date_until" aria-label="{{ __('Until') }}" /></x-filament::input.wrapper>
                </div>
            </div>
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Date range affects activity, new reviews, trends, alerts, tasks, QR scans, review request activity, and reports. It does not change the current official Google rating or total Google reviews.') }}</p>
        </section>

        <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-4" data-dashboard-kpi-cards>
            @foreach ($kpiCards as $card)
                <div class="min-h-36 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                    <p class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ $card['label'] }}</p>
                    <p class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</p>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $card['subtitle'] }}</p>
                    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $card['source']]) }}</p>
                </div>
            @endforeach
        </section>

        <section class="grid gap-4 md:grid-cols-3" data-dashboard-growth-summary>
            @foreach ($growthSummary as $growth)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <p class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ $growth['label'] }}</p>
                            <p class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $growth['reviews'] }} {{ __('reviews') }}</p>
                        </div>
                        <span class="rounded-md bg-teal-50 px-2 py-1 text-xs font-medium text-teal-700 dark:bg-teal-500/10 dark:text-teal-200">
                            {{ $growth['delta'] >= 0 ? '+' : '' }}{{ $growth['delta'] }}
                        </span>
                    </div>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        @if ($growth['state'] === 'started_tracking')
                            {{ __('Started tracking this period') }}
                        @elseif ($growth['state'] === 'no_prior_data')
                            {{ __('No prior data') }}
                        @else
                            {{ ($growth['percent_delta'] ?? 0) >= 0 ? '+' : '' }}{{ $growth['percent_delta'] }}% {{ __('vs previous :period', ['period' => $growth['label']]) }}
                        @endif
                    </p>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: Synced reviews') }}</p>
                </div>
            @endforeach
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-main-dashboard-chart="review-growth-line" data-chart-type="line">
            <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Review growth') }}</h2>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('New reviews over time from synced review rows.') }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Source: Synced reviews') }}</p>
                </div>
                <div class="flex gap-2 text-xs text-gray-500 dark:text-gray-400"><span>{{ __('Reviews') }}</span><span>{{ __('Alerts') }}</span><span>{{ __('Tasks') }}</span></div>
            </div>
            @if ($metadata['enough_trend_data'] && $activityMax > 0)
                <div class="mt-4" data-chart-scroll="none">
                    <svg class="h-auto w-full rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Review growth') }}" preserveAspectRatio="xMidYMid meet">
                        @foreach ([0, $activityMax] as $tick)
                            @php $tickY = $yFor((int) $tick, max(1, $activityMax)); @endphp
                            <line x1="{{ $plotLeft }}" y1="{{ $tickY }}" x2="{{ $chartWidth - $plotRight }}" y2="{{ $tickY }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                            <text x="12" y="{{ $tickY + 4 }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $tick }}</text>
                        @endforeach
                        <polygon fill="#0f766e" fill-opacity="0.12" points="{{ $activityAreaPoints }}" />
                        <polyline fill="none" stroke="#0f766e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $activityPoints }}" />
                        @foreach ($activity as $index => $row)
                            <circle cx="{{ $xFor($index, count($activity)) }}" cy="{{ $yFor((int) $row['review_count'], max(1, $activityMax)) }}" r="3" fill="#0f766e"><title>{{ $row['label'] }}: {{ $row['review_count'] }} {{ __('reviews') }}</title></circle>
                        @endforeach
                    </svg>
                </div>
            @else
                <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Trends appear after Greplio has multiple days of synced activity.') }}</p>
            @endif
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-dashboard-star-breakdown data-chart-type="donut">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Star breakdown') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Source: Business Profile snapshot distribution') }}</p>
                @if ($metadata['enough_distribution_data'])
                    <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-center">
                        <svg class="h-32 w-32 shrink-0" viewBox="0 0 120 120" role="img" aria-label="{{ __('Star breakdown') }}">
                            <circle cx="60" cy="60" r="42" fill="none" stroke="currentColor" class="text-gray-100 dark:text-gray-800" stroke-width="18" />
                            @php $offset = 0; @endphp
                            @foreach ($ratingDistributionRows as $stars => $count)
                                @php $dash = ($count / max(1, $ratingDistributionTotal)) * $donutCircumference; @endphp
                                <circle cx="60" cy="60" r="42" fill="none" stroke="{{ $ratingDistributionColors[(int) $stars] ?? '#0f766e' }}" stroke-width="18" stroke-dasharray="{{ $dash }} {{ $donutCircumference - $dash }}" stroke-dashoffset="-{{ $offset }}" transform="rotate(-90 60 60)" />
                                @php $offset += $dash; @endphp
                            @endforeach
                            <text x="60" y="64" text-anchor="middle" font-size="16" font-weight="600" fill="currentColor" class="text-gray-950 dark:text-white">{{ $stats['google_rating'] ? number_format((float) $stats['google_rating'], 1) : '' }}</text>
                        </svg>
                        <div class="grid flex-1 gap-2 text-sm">
                            @foreach ([5, 4, 3, 2, 1] as $stars)
                                <div class="flex items-center justify-between gap-3"><span>{{ $stars }} {{ __('stars') }}</span><span class="font-medium text-gray-950 dark:text-white">{{ $ratingDistribution[$stars] ?? 0 }}</span></div>
                            @endforeach
                        </div>
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Star distribution appears when Business Profile sync includes distribution data.') }}</p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-dashboard-urgent-alerts>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Urgent alerts') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Top reputation risks that need attention.') }}</p>
                <div class="mt-4 space-y-2">
                    @forelse ($data['urgent_alerts'] as $alert)
                        <div class="rounded-md border border-red-200 bg-red-50 p-3 text-sm dark:border-red-900/60 dark:bg-red-950/30">
                            <div class="flex items-start justify-between gap-3">
                                <div><p class="font-medium text-gray-950 dark:text-white">{{ $alert['location'] }}</p><p class="text-gray-700 dark:text-gray-200">{{ $alert['summary'] }}</p><p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ str($alert['theme'])->headline() }} · {{ $alert['age'] }}</p></div>
                                <a class="shrink-0 text-sm font-medium text-teal-700 dark:text-teal-300" href="{{ $routes['risk_alerts'] }}">{{ __('View review') }}</a>
                            </div>
                        </div>
                    @empty
                        <p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">{{ __('No urgent alerts. Greplio will flag risky reviews that need attention.') }}</p>
                    @endforelse
                </div>
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-main-dashboard-chart="reviews-by-location-bar" data-chart-type="bar">
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Reviews by location') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Google total reviews by location from Business Profile snapshots.') }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: From latest Business Profile sync') }}</p>
            @if ($locationChartRows->isNotEmpty() && $largestProfileReviews > 0)
                <div class="mt-4" data-chart-scroll="none">
                    <svg class="h-auto w-full rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $locationChartWidth }} {{ $locationChartHeight }}" role="img" aria-label="{{ __('Reviews by location') }}" preserveAspectRatio="xMidYMid meet">
                        @foreach ([0, $largestProfileReviews] as $tick)
                            @php $tickX = $locationPlotLeft + (($tick / max(1, $largestProfileReviews)) * $locationPlotWidth); @endphp
                            <line x1="{{ $tickX }}" y1="{{ $locationPlotTop }}" x2="{{ $tickX }}" y2="{{ $locationChartHeight - 24 }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                            <text x="{{ $tickX }}" y="{{ $locationChartHeight - 8 }}" text-anchor="{{ $tick === 0 ? 'start' : 'end' }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $tick }}</text>
                        @endforeach
                        @foreach ($locationChartRows as $location)
                            @php
                                $value = (int) $location['profile_review_count'];
                                $barY = $locationPlotTop + ($loop->index * $locationRowHeight);
                                $barWidth = max(8, ($value / max(1, $largestProfileReviews)) * $locationPlotWidth);
                            @endphp
                            <text x="12" y="{{ $barY + 17 }}" font-size="12" fill="currentColor" class="text-gray-700 dark:text-gray-200">{{ str($location['location'])->limit(28) }}</text>
                            <rect x="{{ $locationPlotLeft }}" y="{{ $barY + 5 }}" width="{{ $barWidth }}" height="16" rx="3" fill="#0f766e">
                                <title>{{ $location['location'] }}: {{ $value }} {{ __('Google reviews') }}</title>
                            </rect>
                            <text x="{{ min($locationChartWidth - 12, $locationPlotLeft + $barWidth + 8) }}" y="{{ $barY + 18 }}" font-size="12" fill="currentColor" class="text-gray-600 dark:text-gray-300">{{ $value }}</text>
                        @endforeach
                    </svg>
                </div>
            @else
                <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Location comparisons appear after Business Profile sync completes.') }}</p>
            @endif
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-location-performance-table>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Location performance') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Location status combines rating, review activity, open risks, tasks, and profile health.') }}</p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full min-w-[760px] text-left text-sm">
                    <thead><tr class="border-b border-gray-200 dark:border-gray-800"><th class="py-2 pr-3">{{ __('Location') }}</th><th class="py-2 pr-3">{{ __('Google rating') }}</th><th class="py-2 pr-3">{{ __('New reviews') }}</th><th class="py-2 pr-3">{{ __('Unanswered') }}</th><th class="py-2 pr-3">{{ __('Risk alerts') }}</th><th class="py-2 pr-3">{{ __('QR scans') }}</th><th class="py-2 pr-3">{{ __('Tasks') }}</th><th class="py-2 pr-3">{{ __('Profile health') }}</th><th class="py-2 pr-3">{{ __('Status') }}</th></tr></thead>
                    <tbody>
                        @forelse ($locations as $location)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-3 font-medium text-gray-950 dark:text-white">{{ $location['location'] }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_rating'] === null ? __('Waiting for sync') : number_format((float) $location['profile_rating'], 2) }}</td>
                                <td class="py-2 pr-3">{{ $location['new_reviews'] }}</td>
                                <td class="py-2 pr-3">{{ $location['unanswered_count'] }}</td>
                                <td class="py-2 pr-3">{{ $location['risk_alerts'] }}</td>
                                <td class="py-2 pr-3">{{ $location['qr_scans'] === null ? __('Not tracked') : $location['qr_scans'] }}</td>
                                <td class="py-2 pr-3">{{ $location['tasks_completed'] }} / {{ $location['open_tasks_count'] }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_health'] === null ? __('Waiting for sync') : $location['profile_health'].'%' }}</td>
                                <td class="py-2 pr-3"><span class="rounded-md bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700 dark:bg-gray-800 dark:text-gray-200">{{ $location['status'] }}</span></td>
                            </tr>
                        @empty
                            <tr><td class="py-3 text-gray-500" colspan="9">{{ __('Waiting for Business Profile sync.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-review-growth-funnel data-chart-type="funnel">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Review growth funnel') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('More funnel stages appear after QR assets and review requests are used.') }}</p>
                <div class="mt-4 space-y-3">
                    @forelse ($availableFunnel as $stage)
                        <div>
                            <div class="flex justify-between gap-3 text-sm"><span>{{ $stage['label'] }}</span><span class="font-medium text-gray-950 dark:text-white">{{ $stage['available'] ? $stage['value'] : __('Not tracked') }}</span></div>
                            <div class="mt-1 h-2 rounded-full bg-gray-100 dark:bg-gray-800"><div class="h-2 rounded-full bg-teal-600" style="width: {{ max(6, (($stage['value'] ?? 0) / max(1, $maxAvailableFunnel)) * 100) }}%"></div></div>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $stage['source']]) }}</p>
                        </div>
                    @empty
                        <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Funnel appears after QR assets or review requests are used.') }}</p>
                    @endforelse
                </div>
                <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">{{ __('Review requests are optional and must ask for honest feedback.') }}</p>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-google-profile-health>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google profile health') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Suggestions are advisory. Confirm accuracy before publishing. Greplio does not post to Google automatically.') }}</p>
                <dl class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800"><dt class="text-xs uppercase text-gray-500">{{ __('Health score') }}</dt><dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $profileHealth['score'] === null ? __('Waiting for sync') : $profileHealth['score'].'%' }}</dd></div>
                    <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800"><dt class="text-xs uppercase text-gray-500">{{ __('Missing photos') }}</dt><dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $profileHealth['missing_photos'] }}</dd></div>
                    <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800"><dt class="text-xs uppercase text-gray-500">{{ __('Open SEO suggestions') }}</dt><dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $profileHealth['open_seo_suggestions'] }}</dd></div>
                    <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800"><dt class="text-xs uppercase text-gray-500">{{ __('Profile sync status') }}</dt><dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ str($profileHealth['sync_status'])->headline() }}</dd></div>
                </dl>
                <a href="{{ $routes['seo_suggestions'] }}" class="mt-4 inline-flex text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('View SEO suggestions') }}</a>
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-recommended-actions>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Recommended actions') }}</h2>
            <div class="mt-4 grid gap-3 lg:grid-cols-2">
                @forelse ($data['recommended_actions'] as $action)
                    <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                        <div class="flex items-start justify-between gap-3"><div><p class="font-medium text-gray-950 dark:text-white">{{ $action['title'] }}</p><p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $action['reason'] }}</p></div><span class="rounded-md bg-teal-50 px-2 py-1 text-xs font-medium text-teal-700 dark:bg-teal-500/10 dark:text-teal-200">{{ $action['priority'] }}</span></div>
                        @if (isset($routes[$action['route']]))
                            <a href="{{ $routes[$action['route']] }}" class="mt-3 inline-flex text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Open') }}</a>
                        @endif
                    </div>
                @empty
                    <p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">{{ __('Nothing urgent right now. Greplio will add recommendations as new reviews, risks, and tasks appear.') }}</p>
                @endforelse
            </div>
        </section>
    </div>
</x-filament-panels::page>
