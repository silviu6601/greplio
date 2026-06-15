<x-filament-panels::page>
    @php
        $data = $this->commandCenterData();
        $stats = $data['stats'];
        $metadata = $data['metadata'];
        $activity = collect($data['review_activity_over_time']);
        $ratingTrend = collect($data['rating_trend']);
        $locations = collect($data['locations']);
        $growthSummary = collect($data['growth_summary']);
        $ratingDistribution = $data['rating_distribution'];
        $riskDistribution = $data['risk_distribution'];
        $scorecards = $this->atRiskLocationScorecards();
        $setup = $this->setupSummary();
        $setupPercent = $setup === null ? 0 : max(0, min(100, (int) $setup['percent']));
        $lastSynced = $metadata['last_profile_sync_at'] ?: $metadata['last_review_sync_at'];
        $chartWidth = 720;
        $chartHeight = 190;
        $plotLeft = 42;
        $plotRight = 18;
        $plotTop = 18;
        $plotBottom = 28;
        $plotWidth = $chartWidth - $plotLeft - $plotRight;
        $plotHeight = $chartHeight - $plotTop - $plotBottom;
        $activityMax = max($activity->pluck('review_count')->all() ?: [0]);
        $xFor = fn (int $index, int $count): float => $plotLeft + ($count <= 1 ? $plotWidth / 2 : ($index / max(1, $count - 1)) * $plotWidth);
        $yFor = fn (int|float $value, int|float $max, int|float $min = 0): float => $plotTop + (($max - $value) / max(0.01, $max - $min)) * $plotHeight;
        $activityPoints = $activity->map(fn (array $row, int $index): string => round($xFor($index, $activity->count()), 2).','.round($yFor((int) $row['review_count'], max(1, $activityMax)), 2))->implode(' ');
        $activityArea = $metadata['enough_trend_data'] && $activityMax > 0 ? $plotLeft.','.($chartHeight - $plotBottom).' '.$activityPoints.' '.($chartWidth - $plotRight).','.($chartHeight - $plotBottom) : '';
        $ratingValues = $ratingTrend->pluck('rating')->filter();
        $ratingMin = max(0, ((float) $ratingValues->min()) - 0.2);
        $ratingMax = min(5, ((float) $ratingValues->max()) + 0.2);
        $ratingPoints = $ratingTrend->map(fn (array $row, int $index): string => round($xFor($index, $ratingTrend->count()), 2).','.round($yFor((float) ($row['rating'] ?? 0), $ratingMax, $ratingMin), 2))->implode(' ');
        $largestProfileReviews = max($locations->pluck('profile_review_count')->filter()->all() ?: [0]);
        $ratingDistributionTotal = array_sum($ratingDistribution);
        $riskDistributionTotal = array_sum($riskDistribution);
        $formatDelta = function (?array $metric): string {
            if ($metric === null) {
                return __('Not tracked');
            }

            $delta = (int) $metric['delta'];
            $prefix = $delta >= 0 ? '+' : '';

            if ($metric['state'] === 'started_tracking') {
                return $prefix.$delta.' '.__('New');
            }

            if ($metric['state'] === 'no_prior_data') {
                return $prefix.$delta.' '.__('No prior data');
            }

            return $prefix.$delta.' ('.(($metric['percent_delta'] ?? 0) >= 0 ? '+' : '').$metric['percent_delta'].'%)';
        };
        $kpiCards = [
            ['label' => __('Reputation score'), 'value' => $data['reputation_score'] === null ? __('Waiting for enough data') : $data['reputation_score'].' / 100', 'source' => __('Stored metrics'), 'help' => __('Rating, growth, replies, risks, tasks, and profile health.')],
            ['label' => __('Google rating'), 'value' => $stats['google_rating'] === null ? __('Waiting for Business Profile sync') : number_format((float) $stats['google_rating'], 2), 'source' => __('Business Profile snapshot'), 'help' => __('Official current Google profile rating.')],
            ['label' => __('Google total reviews'), 'value' => $metadata['data_source'] === 'no_data' ? __('Waiting for sync') : number_format((int) $stats['google_total_reviews']), 'source' => __('Business Profile snapshot'), 'help' => __('Official profile total across selected locations.')],
            ['label' => __('New reviews'), 'value' => $stats['new_reviews_current_period'], 'source' => __('Synced reviews'), 'help' => __('Imported during selected period.')],
            ['label' => __('Risk alerts'), 'value' => $stats['open_risk_alerts'], 'source' => __('Synced review analysis'), 'help' => __('Open alerts, including '.$stats['urgent_risk_alerts'].' urgent.')],
            ['label' => __('Unanswered'), 'value' => $stats['unanswered_reviews'], 'source' => __('Synced reviews'), 'help' => __('Reviews without owner response.')],
            ['label' => __('QR / link scans'), 'value' => __('Not tracked yet'), 'source' => __('QR tracking'), 'help' => __('Tracking begins after QR assets are used.')],
            ['label' => __('Open staff tasks'), 'value' => $stats['open_staff_tasks'], 'source' => __('Staff tasks'), 'help' => $stats['overdue_tasks'].' '.__('overdue')],
        ];
    @endphp

    <div class="space-y-6" data-reputation-command-center>
        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-dashboard-header-filters>
            <div class="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between">
                <div>
                    <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Dashboard') }}</p>
                    <h1 class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ __('Reputation Command Center') }}</h1>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ __('Track reviews, risks, location health, QR growth, tasks, and recommended actions.') }}</p>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $lastSynced ? __('Last synced :time', ['time' => \Illuminate\Support\Carbon::parse($lastSynced)->diffForHumans()]) : __('Waiting for first sync') }}</p>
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
                            <option value="24_hours">{{ __('24 hours') }}</option>
                            <option value="7_days">{{ __('7 days') }}</option>
                            <option value="31_days">{{ __('31 days') }}</option>
                            <option value="90_days">{{ __('90 days') }}</option>
                            <option value="custom">{{ __('Custom') }}</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="date_from" aria-label="{{ __('Start date') }}" /></x-filament::input.wrapper>
                    <x-filament::input.wrapper><x-filament::input type="date" wire:model.live="date_until" aria-label="{{ __('End date') }}" /></x-filament::input.wrapper>
                </div>
            </div>
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Date range affects activity, growth, alerts, tasks, QR scans, and review trends. It does not change the current official Google rating or total Google reviews.') }}</p>
        </section>

        <section class="grid gap-3 md:grid-cols-2 xl:grid-cols-4" data-dashboard-kpi-cards>
            @foreach ($kpiCards as $card)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" title="{{ $card['help'] }}">
                    <p class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ $card['label'] }}</p>
                    <p class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</p>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $card['source']]) }}</p>
                </div>
            @endforeach
        </section>

        <section class="grid gap-3 lg:grid-cols-3" data-dashboard-growth-summary>
            @foreach ($growthSummary as $window)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ $window['label'] }} {{ __('growth') }}</h2>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('vs :period', ['period' => $window['previous_label']]) }}</span>
                    </div>
                    <dl class="mt-3 grid gap-2 text-sm">
                        <div class="flex justify-between gap-3"><dt>{{ __('Reviews') }}</dt><dd class="font-medium text-gray-950 dark:text-white">{{ $formatDelta($window['metrics']['new_reviews']) }}</dd></div>
                        <div class="flex justify-between gap-3"><dt>{{ __('Unanswered') }}</dt><dd class="font-medium text-gray-950 dark:text-white">{{ $formatDelta($window['metrics']['unanswered_reviews']) }}</dd></div>
                        <div class="flex justify-between gap-3"><dt>{{ __('Risks opened') }}</dt><dd class="font-medium text-gray-950 dark:text-white">{{ $formatDelta($window['metrics']['risk_alerts']) }}</dd></div>
                        <div class="flex justify-between gap-3"><dt>{{ __('Requests sent') }}</dt><dd class="font-medium text-gray-950 dark:text-white">{{ $formatDelta($window['metrics']['review_requests_sent']) }}</dd></div>
                    </dl>
                </div>
            @endforeach
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-main-dashboard-chart="review-activity-line" data-chart-type="line">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white" title="{{ __('Synced reviews imported during the selected date range.') }}">{{ __('Review activity') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('New synced reviews by day.') }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: Synced reviews') }}</p>
                @if ($metadata['enough_trend_data'] && $activityMax > 0)
                    <div class="mt-4" data-chart-scroll="none">
                        <svg class="h-auto w-full rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Review activity') }}" preserveAspectRatio="xMidYMid meet">
                            <polygon fill="#0f766e" fill-opacity="0.12" points="{{ $activityArea }}" />
                            <polyline fill="none" stroke="#0f766e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $activityPoints }}" />
                            @foreach ($activity as $index => $row)
                                <circle cx="{{ $xFor($index, $activity->count()) }}" cy="{{ $yFor((int) $row['review_count'], max(1, $activityMax)) }}" r="3" fill="#0f766e"><title>{{ $row['label'] }}: {{ $row['review_count'] }}</title></circle>
                            @endforeach
                        </svg>
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Need more synced review days to show a trend.') }}</p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-main-dashboard-chart="official-rating-trend" data-chart-type="line">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white" title="{{ __('Official rating trend uses historical Business Profile snapshots only.') }}">{{ __('Official rating trend') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Google rating from profile snapshot history.') }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: Business Profile snapshots') }}</p>
                @if ($metadata['enough_rating_trend_data'] && $ratingValues->count() > 1)
                    <div class="mt-4" data-chart-scroll="none">
                        <svg class="h-auto w-full rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Official rating trend') }}" preserveAspectRatio="xMidYMid meet">
                            <polyline fill="none" stroke="#2563eb" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $ratingPoints }}" />
                            @foreach ($ratingTrend as $index => $row)
                                <circle cx="{{ $xFor($index, $ratingTrend->count()) }}" cy="{{ $yFor((float) ($row['rating'] ?? 0), $ratingMax, $ratingMin) }}" r="3" fill="#2563eb"><title>{{ $row['label'] }}: {{ $row['rating'] }}</title></circle>
                            @endforeach
                        </svg>
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Waiting for profile snapshot history.') }}</p>
                @endif
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-3">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-main-dashboard-chart="reviews-by-location-bar" data-chart-type="bar">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Reviews by location') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Official Google total reviews by location.') }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: Business Profile snapshots') }}</p>
                <div class="mt-4 space-y-3">
                    @forelse ($locations->take(6) as $location)
                        <div>
                            <div class="mb-1 flex justify-between gap-3 text-sm"><span class="truncate">{{ $location['location'] }}</span><span>{{ $location['profile_review_count'] ?? __('Waiting') }}</span></div>
                            <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800"><div class="h-2 rounded-full bg-teal-600" style="width: {{ $largestProfileReviews > 0 && $location['profile_review_count'] !== null ? max(4, ((int) $location['profile_review_count'] / $largestProfileReviews) * 100) : 0 }}%"></div></div>
                        </div>
                    @empty
                        <p class="text-sm text-gray-500">{{ __('Location comparisons appear after profile sync.') }}</p>
                    @endforelse
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-main-dashboard-chart="rating-distribution" data-chart-type="distribution">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Rating distribution') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('1-star to 5-star profile distribution.') }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: Business Profile snapshot distribution') }}</p>
                @if ($metadata['enough_distribution_data'])
                    <div class="mt-4 space-y-2">
                        @foreach ([5, 4, 3, 2, 1] as $stars)
                            <div class="flex items-center gap-2 text-sm"><span class="w-10">{{ $stars }}{{ __(' star') }}</span><div class="h-2 flex-1 rounded-full bg-gray-100 dark:bg-gray-800"><div class="h-2 rounded-full bg-yellow-500" style="width: {{ $ratingDistributionTotal > 0 ? max(4, (($ratingDistribution[$stars] ?? 0) / $ratingDistributionTotal) * 100) : 0 }}%"></div></div><span class="w-10 text-right">{{ $ratingDistribution[$stars] ?? 0 }}</span></div>
                        @endforeach
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Rating distribution appears when the profile sync includes distribution data.') }}</p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-main-dashboard-chart="alert-severity-split" data-chart-type="distribution">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Alert severity') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Open risk alerts by severity.') }}</p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: Risk alerts') }}</p>
                @if ($riskDistributionTotal > 0)
                    <div class="mt-4 space-y-2">
                        @foreach ($riskDistribution as $severity => $count)
                            <div class="flex items-center gap-2 text-sm"><span class="w-16">{{ str($severity)->headline() }}</span><div class="h-2 flex-1 rounded-full bg-gray-100 dark:bg-gray-800"><div class="h-2 rounded-full bg-red-500" style="width: {{ max(4, ($count / $riskDistributionTotal) * 100) }}%"></div></div><span class="w-8 text-right">{{ $count }}</span></div>
                        @endforeach
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">{{ __('No open risk alerts.') }}</p>
                @endif
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-3">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-location-scorecards-overview>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Location health') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Top accessible locations needing attention.') }}</p>
                <div class="mt-4 space-y-3">
                    @forelse ($scorecards as $scorecard)
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0"><p class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $scorecard['location_name'] }}</p><p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Score :score', ['score' => $scorecard['score']]) }}</p></div>
                                <span class="rounded-md bg-amber-50 px-2 py-1 text-xs font-medium text-amber-700 dark:bg-amber-500/10 dark:text-amber-200">{{ __($scorecard['health_label']) }}</span>
                            </div>
                        </div>
                    @empty
                        <p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200">{{ __('No at-risk locations in your accessible locations.') }}</p>
                    @endforelse
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-what-needs-attention>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('What needs attention') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Recommended actions from real Greplio records.') }}</p>
                <div class="mt-4 space-y-2">
                    @forelse ($data['what_needs_attention'] as $item)
                        <div class="flex items-center justify-between gap-3 rounded-md border border-gray-200 px-3 py-2 dark:border-gray-800"><div><p class="text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</p><p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['source'] }}</p></div><span class="text-lg font-semibold text-gray-950 dark:text-white">{{ $item['value'] }}</span></div>
                    @empty
                        <p class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200">{{ __('Nothing urgent right now.') }}</p>
                    @endforelse
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-google-profile-health>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google profile health') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('SEO suggestions are advisory and require human review.') }}</p>
                <dl class="mt-4 grid gap-3 text-sm">
                    <div class="flex justify-between gap-3"><dt>{{ __('Health score') }}</dt><dd class="font-medium text-gray-950 dark:text-white">{{ $data['profile_health']['score'] === null ? __('Waiting for sync') : $data['profile_health']['score'].'%' }}</dd></div>
                    <div class="flex justify-between gap-3"><dt>{{ __('Open SEO suggestions') }}</dt><dd class="font-medium text-gray-950 dark:text-white">{{ $data['profile_health']['open_seo_suggestions'] }}</dd></div>
                    <div class="flex justify-between gap-3"><dt>{{ __('QR tracking') }}</dt><dd class="font-medium text-gray-950 dark:text-white">{{ __('Tracking begins after QR assets are used') }}</dd></div>
                </dl>
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-recent-activity>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Recent activity') }}</h2>
                <div class="mt-4 space-y-2">
                    @forelse ($data['recent_activity'] as $item)
                        <div class="rounded-md border border-gray-200 px-3 py-2 dark:border-gray-800"><p class="text-sm font-medium text-gray-950 dark:text-white">{{ $item['label'] }}</p><p class="text-xs text-gray-500 dark:text-gray-400">{{ $item['source'] }} - {{ \Illuminate\Support\Carbon::parse($item['happened_at'])->diffForHumans() }}</p></div>
                    @empty
                        <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Recent activity appears after syncs, reviews, drafts, alerts, suggestions, or tasks are created.') }}</p>
                    @endforelse
                </div>
            </div>

            <div x-data="{ open: localStorage.getItem('greplio_setup_hidden') !== '1' }" x-show="open" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-greplio-dashboard-start-here>
                <div class="flex items-start justify-between gap-3">
                    <div><h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Getting started') }}</h2><p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Keep setup visible without letting it dominate the command center.') }}</p></div>
                    <button type="button" class="text-sm text-gray-500 hover:text-gray-900 dark:hover:text-white" x-on:click="localStorage.setItem('greplio_setup_hidden', '1'); open = false">{{ __('Dismiss') }}</button>
                </div>
                @if ($setup !== null)
                    <div class="mt-4 flex items-center justify-between text-sm"><span>{{ __('Setup progress') }}</span><span>{{ $setup['completed'] }} / {{ $setup['total'] }} - {{ $setupPercent }}%</span></div>
                    <div class="mt-2 h-2 rounded-full bg-gray-100 dark:bg-gray-800"><div class="h-2 rounded-full bg-teal-600" style="width: {{ $setupPercent }}%"></div></div>
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ ($setup['next'] ?? null) === null ? __('Setup complete.') : __('Next: :step', ['step' => $setup['next']['title']]) }}</p>
                @endif
                <div class="mt-4 flex flex-wrap gap-3">
                    <a href="{{ \App\Filament\Dashboard\Pages\SetupGreplio::getUrl() }}" class="inline-flex rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white dark:bg-white dark:text-gray-950">{{ __('Open setup guide') }}</a>
                    <a href="{{ \App\Filament\Dashboard\Pages\GreplioDocumentation::getUrl() }}" class="inline-flex rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 dark:border-gray-700 dark:text-gray-200">{{ __('Learn how Greplio works') }}</a>
                </div>
            </div>
        </section>
    </div>
</x-filament-panels::page>
