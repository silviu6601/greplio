<x-filament-panels::page>
    @php
        $data = $this->overviewData();
        $onboarding = $this->onboardingChecklist();
        $atRiskScorecards = $this->atRiskLocationScorecards();
        $stats = $data['stats'];
        $averageRatingOverTime = $data['average_rating_over_time'];
        $starRatingsOverTime = $data['star_ratings_over_time'];
        $operationsTrend = $data['operations_trend'];
        $starMax = max(array_values($data['star_distribution']) ?: [0]);
        $riskMax = max(array_values($data['risk_distribution']) ?: [0]);
        $chartWidth = 720;
        $chartHeight = 240;
        $plotLeft = 44;
        $plotRight = 20;
        $plotTop = 18;
        $plotBottom = 38;
        $plotWidth = $chartWidth - $plotLeft - $plotRight;
        $plotHeight = $chartHeight - $plotTop - $plotBottom;
        $xFor = fn (int $index, int $count): float => $plotLeft + ($count <= 1 ? $plotWidth / 2 : ($index / max(1, $count - 1)) * $plotWidth);
        $yFor = fn (float $value, float $min, float $max): float => $plotTop + (($max - $value) / max(1, $max - $min)) * $plotHeight;
        $pointsFor = function (array $rows, callable $valueCallback, float $min, float $max) use ($xFor, $yFor): string {
            $count = count($rows);
            $points = [];

            foreach ($rows as $index => $row) {
                $value = $valueCallback($row);

                if ($value === null) {
                    continue;
                }

                $points[] = round($xFor($index, $count), 2).','.round($yFor((float) $value, $min, $max), 2);
            }

            return implode(' ', $points);
        };
        $allStarCounts = collect($starRatingsOverTime)->flatMap(fn (array $row): array => array_values($row['counts']))->all();
        $starTrendMax = max($allStarCounts ?: [0]);
        $operationMax = max(collect($operationsTrend)
            ->flatMap(fn (array $row): array => [
                $row['unanswered_reviews'],
                $row['high_risk_alerts'],
                $row['pending_reply_drafts'],
            ])
            ->all() ?: [0]);
        $statCards = [
            ['label' => __('Average Rating'), 'value' => number_format((float) $stats['average_rating'], 2), 'tooltip' => __('Average rating from reviews in the selected period.')],
            ['label' => __('Total Reviews'), 'value' => $stats['total_reviews'], 'tooltip' => __('Total local reviews synced for the selected location scope.')],
            ['label' => __('New Reviews'), 'value' => $stats['new_reviews'], 'tooltip' => __('Reviews created in the selected date range.')],
            ['label' => __('Unanswered Reviews'), 'value' => $stats['unanswered_reviews'], 'tooltip' => __('Reviews without an owner reply.')],
            ['label' => __('Pending Reply Drafts'), 'value' => $stats['pending_reply_drafts'], 'tooltip' => __('Draft replies not yet manually published.')],
            ['label' => __('High/Critical Alerts'), 'value' => $stats['high_critical_alerts'], 'tooltip' => __('High or critical review intelligence alerts.')],
            ['label' => __('Business Profile Rating'), 'value' => $stats['business_profile_rating'] ?? __('No synced Business Profile data yet'), 'tooltip' => __('Latest synced Business Profile rating when available.')],
            ['label' => __('Business Profile Review Count'), 'value' => $stats['business_profile_review_count'] ?? __('Not available'), 'tooltip' => __('Latest synced Google Business Profile snapshot review count.')],
            ['label' => __('Open SEO suggestions'), 'value' => $stats['open_seo_suggestions'], 'tooltip' => __('Open SEO suggestions for manual review.')],
            ['label' => __('Upcoming SEO opportunities'), 'value' => $stats['upcoming_seo_opportunities'], 'tooltip' => __('Upcoming local event and seasonal opportunities.')],
            ['label' => __('Event-based suggestions'), 'value' => $stats['event_based_suggestions'], 'tooltip' => __('Suggestions tied to real or planned event context.')],
            ['label' => __('Seasonal suggestions'), 'value' => $stats['seasonal_suggestions'], 'tooltip' => __('Suggestions created from the seasonal calendar.')],
            ['label' => __('Locations with no recent posts'), 'value' => $stats['locations_with_no_recent_posts'], 'tooltip' => __('Locations where latest synced post is missing or older than 30 days.')],
            ['label' => __('Locations needing photos'), 'value' => $stats['locations_needing_photos'], 'tooltip' => __('Locations with low or missing safe photo signals.')],
            ['label' => __('High priority SEO suggestions'), 'value' => $stats['high_priority_seo_suggestions'], 'tooltip' => __('High and critical SEO suggestions still open.')],
        ];
@endphp

<div class="mb-6 rounded-lg bg-sky-50 px-4 py-3 text-sm text-sky-900 ring-1 ring-sky-700/20 dark:bg-sky-500/10 dark:text-sky-100 dark:ring-sky-400/30">
    <a class="font-medium underline" href="{{ \App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource::getUrl('index') }}">{{ __('Location SEO Suggestions') }}</a>
    <span class="ml-2">{{ __('Suggestions only. Confirm accuracy before publishing. Greplio does not post to Google automatically.') }}</span>
</div>

    <div class="space-y-6">
        @if ($onboarding !== null)
            @if ($onboarding['completed'] < $onboarding['total'])
                <section class="rounded-lg border border-teal-200 bg-teal-50 p-5 shadow-sm dark:border-teal-900/60 dark:bg-teal-950/40" data-greplio-dashboard-start-here>
                    <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                        <div class="max-w-3xl">
                            <p class="text-sm font-medium text-teal-800 dark:text-teal-200">{{ __('Start Here') }}</p>
                            <h2 class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ __('Start here: set up Greplio') }}</h2>
                            <p class="mt-2 text-sm text-teal-900 dark:text-teal-100">
                                {{ __('Connect your first Google Business Profile so Greplio can import reviews, monitor risks, create tasks, and build your location dashboard.') }}
                            </p>
                            <p class="mt-2 text-sm text-teal-800 dark:text-teal-200">
                                {{ __('Setup usually starts with connecting a Google Business Profile. You can add a location manually later if needed.') }}
                            </p>
                        </div>
                        <a href="{{ \App\Filament\Dashboard\Pages\SetupGreplio::getUrl() }}" class="inline-flex shrink-0 items-center justify-center rounded-md bg-gray-950 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                            {{ __('Go to Setup Greplio') }}
                        </a>
                    </div>
                </section>
            @endif

            <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-greplio-onboarding-checklist>
                <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Start Here') }}</p>
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Set up Greplio') }}</h2>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            {{ __(':completed of :total complete', ['completed' => $onboarding['completed'], 'total' => $onboarding['total']]) }}
                            <span class="text-gray-400">/</span>
                            {{ $onboarding['percent'] }}%
                        </p>
                    </div>
                    <div class="w-full md:max-w-xs">
                        <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                            <div class="h-2 rounded-full bg-emerald-600" style="width: {{ $onboarding['percent'] }}%"></div>
                        </div>
                        <a href="{{ \App\Filament\Dashboard\Pages\SetupGreplio::getUrl() }}" class="mt-3 inline-flex text-sm font-medium text-teal-700 underline dark:text-teal-300">
                            {{ __('Open full setup guide') }}
                        </a>
                    </div>
                </div>

                @if ($onboarding['completed'] === $onboarding['total'])
                    <p class="mt-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                        {{ __('Setup complete. Greplio is ready for daily reputation operations.') }}
                    </p>
                @else
                    @if (($onboarding['next'][0]['key'] ?? null) === 'google_profile')
                        <p class="mt-4 rounded-md bg-sky-50 px-3 py-2 text-sm text-sky-900 ring-1 ring-sky-700/10 dark:bg-sky-500/10 dark:text-sky-100 dark:ring-sky-400/20">
                            {{ __('Start by connecting your Google Business Profile. Greplio uses it to confirm the location, import reviews, monitor risks, and build scorecards.') }}
                        </p>
                    @endif
                    <div class="mt-4 grid gap-3 lg:grid-cols-3">
                        @foreach ($onboarding['next'] as $item)
                            <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                                <div class="text-sm font-medium text-gray-950 dark:text-white">{{ $item['title'] }}</div>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $item['description'] }}</p>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $item['expectation'] }}</p>
                                @if (($item['meta']['plan_limit'] ?? null) !== null)
                                    <p class="mt-2 text-sm text-sky-700 dark:text-sky-300">{{ $item['meta']['plan_limit'] }}</p>
                                @endif
                                @if ($item['action_url'] !== null)
                                    <a href="{{ $item['action_url'] }}" class="mt-3 inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                                        {{ $item['action_label'] }}
                                    </a>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>
        @endif

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-location-scorecards-overview>
            <div class="flex flex-col gap-1">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Location scorecards') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Top accessible locations needing attention.') }}</p>
            </div>

            @if ($atRiskScorecards === [])
                <p class="mt-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                    {{ __('No at-risk locations in your accessible locations.') }}
                </p>
            @else
                <div class="mt-4 grid gap-3 lg:grid-cols-3">
                    @foreach ($atRiskScorecards as $scorecard)
                        @php
                            $badgeClass = match ($scorecard['health_label']) {
                                'At Risk' => 'bg-red-50 text-red-700 ring-red-600/20 dark:bg-red-500/10 dark:text-red-200 dark:ring-red-400/20',
                                'Watch' => 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20',
                                default => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20',
                            };
                            $metrics = $scorecard['metrics'];
                        @endphp
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $scorecard['location_name'] }}</div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Score :score', ['score' => $scorecard['score']]) }}</div>
                                </div>
                                <span class="shrink-0 rounded-full px-2 py-1 text-xs font-medium ring-1 {{ $badgeClass }}">
                                    {{ __($scorecard['health_label']) }}
                                </span>
                            </div>

                            <dl class="mt-3 grid grid-cols-2 gap-2 text-xs">
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Rating') }}</dt>
                                    <dd class="font-medium text-gray-950 dark:text-white">{{ number_format((float) $metrics['average_rating'], 2) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Reviews') }}</dt>
                                    <dd class="font-medium text-gray-950 dark:text-white">{{ $metrics['review_count'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Open risk') }}</dt>
                                    <dd class="font-medium text-gray-950 dark:text-white">{{ $metrics['risky_reviews_open'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Overdue tasks') }}</dt>
                                    <dd class="font-medium text-gray-950 dark:text-white">{{ $metrics['overdue_tasks'] }}</dd>
                                </div>
                            </dl>

                            @if ($scorecard['action_url'] !== null)
                                <a href="{{ $scorecard['action_url'] }}" class="mt-3 inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                                    {{ __('Open location') }}
                                </a>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="grid gap-3 md:grid-cols-4">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="period" aria-label="{{ __('Period') }}">
                        <option value="weekly">{{ __('Weekly') }}</option>
                        <option value="monthly">{{ __('Monthly') }}</option>
                        <option value="custom">{{ __('Custom') }}</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live="date_from" aria-label="{{ __('From') }}" />
                </x-filament::input.wrapper>
                <x-filament::input.wrapper>
                    <x-filament::input type="date" wire:model.live="date_until" aria-label="{{ __('Until') }}" />
                </x-filament::input.wrapper>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="location_id" aria-label="{{ __('Location') }}">
                        <option value="">{{ __('All locations') }}</option>
                        @foreach ($this->locationOptions() as $locationId => $locationName)
                            <option value="{{ $locationId }}">{{ $locationName }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="average-rating-over-time">
            <div class="flex flex-col gap-1">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Average Rating Over Time') }}</h2>
                <p class="text-sm text-gray-500">{{ __('Y-axis is fixed from 1 to 5. Hover a point for the date bucket and average rating.') }}</p>
                <div class="mt-2 flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300" data-chart-legend="average-rating">
                    <span class="h-2 w-6 rounded-full bg-emerald-600"></span>
                    <span>{{ __('Average Rating') }}</span>
                </div>
            </div>
            @if (collect($averageRatingOverTime)->contains(fn (array $row): bool => $row['rating'] !== null))
                <div class="mt-4 overflow-x-auto">
                    <svg class="min-w-[720px] rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Average Rating Over Time') }}">
                        @foreach ([1, 2, 3, 4, 5] as $ratingTick)
                            @php $tickY = $yFor($ratingTick, 1, 5); @endphp
                            <line x1="{{ $plotLeft }}" y1="{{ $tickY }}" x2="{{ $chartWidth - $plotRight }}" y2="{{ $tickY }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                            <text x="12" y="{{ $tickY + 4 }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $ratingTick }}</text>
                        @endforeach
                        <polyline fill="none" stroke="#059669" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $pointsFor($averageRatingOverTime, fn (array $row): mixed => $row['rating'], 1, 5) }}" />
                        @foreach ($averageRatingOverTime as $index => $row)
                            @if ($row['rating'] !== null)
                                <circle cx="{{ $xFor($index, count($averageRatingOverTime)) }}" cy="{{ $yFor((float) $row['rating'], 1, 5) }}" r="4" fill="#059669">
                                    <title>{{ $row['label'] }}: {{ __('average rating') }} {{ number_format((float) $row['rating'], 2) }}, {{ __('reviews') }} {{ $row['review_count'] }}</title>
                                </circle>
                            @endif
                        @endforeach
                        @foreach ($averageRatingOverTime as $index => $row)
                            @if ($loop->first || $loop->last)
                                <text x="{{ $xFor($index, count($averageRatingOverTime)) }}" y="{{ $chartHeight - 12 }}" text-anchor="{{ $loop->first ? 'start' : 'end' }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $row['label'] }}</text>
                            @endif
                        @endforeach
                    </svg>
                </div>
            @else
                <p class="mt-4 text-sm text-gray-500">{{ __('No average rating data for this period.') }}</p>
                <p class="text-sm text-gray-500">{{ __('No chart data for the selected filters.') }}</p>
            @endif
        </section>

        <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            @foreach ($statCards as $card)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" title="{{ $card['tooltip'] }}">
                    <div class="text-xs font-medium uppercase text-gray-500">{{ $card['label'] }}</div>
                    <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</div>
                </div>
            @endforeach
        </section>

        <section class="rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900 dark:border-blue-900/60 dark:bg-blue-950/40 dark:text-blue-100">
            <p>{{ __('Business Profile rating comes from the latest synced snapshot when available. AI replies are drafts only. Greplio does not post to Google.') }}</p>
            @if (($stats['business_profile_rating'] ?? null) === null)
                <p class="mt-1">{{ __('No Business Profile snapshot yet. Add or connect a location first, then run Sync Business Profile Now or wait for monitoring.') }}</p>
            @endif
            @if ((int) $stats['pending_reply_drafts'] === 0)
                <p class="mt-1">{{ __('No reply drafts pending.') }}</p>
            @endif
        </section>

        <section
            class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900"
            data-overview-chart="star-ratings-over-time"
            x-data="{ stars: { one: true, two: true, three: true, four: true, five: true } }"
        >
            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Star Ratings Over Time') }}</h2>
                    <p class="text-sm text-gray-500">{{ __('Counts of 1-5 star reviews by date bucket. Toggle each star series and hover points for counts.') }}</p>
                </div>
                <div class="flex flex-wrap gap-2 text-sm" data-chart-legend="star-ratings">
                    @foreach ([1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five'] as $star => $state)
                        <label class="inline-flex items-center gap-2 rounded-md border border-gray-200 px-2 py-1 dark:border-gray-700">
                            <input type="checkbox" x-model="stars.{{ $state }}" />
                            <span>{{ __(":star star", ['star' => $star]) }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
            @if ($starTrendMax > 0)
                <div class="mt-4 overflow-x-auto">
                    <svg class="min-w-[720px] rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Star Ratings Over Time') }}">
                        @foreach ([0, $starTrendMax] as $tick)
                            @php $tickY = $yFor((float) $tick, 0, max(1, $starTrendMax)); @endphp
                            <line x1="{{ $plotLeft }}" y1="{{ $tickY }}" x2="{{ $chartWidth - $plotRight }}" y2="{{ $tickY }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                            <text x="12" y="{{ $tickY + 4 }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $tick }}</text>
                        @endforeach
                        @foreach ([1 => ['one', '#ef4444'], 2 => ['two', '#f97316'], 3 => ['three', '#eab308'], 4 => ['four', '#22c55e'], 5 => ['five', '#0ea5e9']] as $star => [$state, $color])
                            <g x-show="stars.{{ $state }}">
                                <polyline fill="none" stroke="{{ $color }}" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" points="{{ $pointsFor($starRatingsOverTime, fn (array $row): int => $row['counts'][$star] ?? 0, 0, max(1, $starTrendMax)) }}" />
                                @foreach ($starRatingsOverTime as $index => $row)
                                    <circle cx="{{ $xFor($index, count($starRatingsOverTime)) }}" cy="{{ $yFor((float) ($row['counts'][$star] ?? 0), 0, max(1, $starTrendMax)) }}" r="3" fill="{{ $color }}">
                                        <title>{{ $row['label'] }}: {{ $star }} {{ __('star') }} = {{ $row['counts'][$star] ?? 0 }}</title>
                                    </circle>
                                @endforeach
                            </g>
                        @endforeach
                    </svg>
                </div>
            @else
                <p class="mt-4 text-sm text-gray-500">{{ __('No star rating data for this period.') }}</p>
                <p class="text-sm text-gray-500">{{ __('No chart data for the selected filters.') }}</p>
            @endif
        </section>

        <section
            class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900"
            data-overview-chart="operations-trend"
            x-data="{ ops: { unanswered_reviews: true, high_risk_alerts: true, pending_reply_drafts: true } }"
        >
            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Operations Trend') }}</h2>
                    <p class="text-sm text-gray-500">{{ __('Operational workload over time. Toggle operational series and hover points for counts.') }}</p>
                </div>
                <div class="flex flex-wrap gap-2 text-sm" data-chart-legend="operations-trend">
                    @foreach ([
                        'unanswered_reviews' => __('Unanswered Reviews'),
                        'high_risk_alerts' => __('High-Risk Alerts'),
                        'pending_reply_drafts' => __('Pending Reply Drafts'),
                    ] as $seriesKey => $seriesLabel)
                        <label class="inline-flex items-center gap-2 rounded-md border border-gray-200 px-2 py-1 dark:border-gray-700">
                            <input type="checkbox" x-model="ops.{{ $seriesKey }}" />
                            <span>{{ $seriesLabel }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
            @if ($operationMax > 0)
                <div class="mt-4 overflow-x-auto">
                    <svg class="min-w-[720px] rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Operations Trend') }}">
                        @foreach ([0, $operationMax] as $tick)
                            @php $tickY = $yFor((float) $tick, 0, max(1, $operationMax)); @endphp
                            <line x1="{{ $plotLeft }}" y1="{{ $tickY }}" x2="{{ $chartWidth - $plotRight }}" y2="{{ $tickY }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                            <text x="12" y="{{ $tickY + 4 }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $tick }}</text>
                        @endforeach
                        @foreach ([
                            'unanswered_reviews' => ['color' => '#f97316', 'label' => __('Unanswered Reviews')],
                            'high_risk_alerts' => ['color' => '#ef4444', 'label' => __('High-Risk Alerts')],
                            'pending_reply_drafts' => ['color' => '#6366f1', 'label' => __('Pending Reply Drafts')],
                        ] as $seriesKey => $series)
                            <g x-show="ops.{{ $seriesKey }}">
                                <polyline fill="none" stroke="{{ $series['color'] }}" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" points="{{ $pointsFor($operationsTrend, fn (array $row): int => $row[$seriesKey] ?? 0, 0, max(1, $operationMax)) }}" />
                                @foreach ($operationsTrend as $index => $row)
                                    <circle cx="{{ $xFor($index, count($operationsTrend)) }}" cy="{{ $yFor((float) ($row[$seriesKey] ?? 0), 0, max(1, $operationMax)) }}" r="3" fill="{{ $series['color'] }}">
                                        <title>{{ $row['label'] }}: {{ $series['label'] }} = {{ $row[$seriesKey] ?? 0 }}</title>
                                    </circle>
                                @endforeach
                            </g>
                        @endforeach
                    </svg>
                </div>
            @else
                <p class="mt-4 text-sm text-gray-500">{{ __('No operational trend data for this period.') }}</p>
                <p class="text-sm text-gray-500">{{ __('No chart data for the selected filters.') }}</p>
            @endif
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="star-distribution">
                <h2 class="font-semibold text-gray-950 dark:text-white">{{ __('Current Period Star Distribution') }}</h2>
                <p class="text-sm text-gray-500">{{ __('1, 2, 3, 4, and 5 star review counts.') }}</p>
                <div class="mt-4 space-y-3">
                    @foreach ($data['star_distribution'] as $stars => $count)
                        <div>
                            <div class="mb-1 flex justify-between text-sm">
                                <span>{{ $stars }} {{ __('star') }}</span>
                                <span>{{ $count }}</span>
                            </div>
                            <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                <div class="h-2 rounded-full bg-yellow-500" style="width: {{ $starMax > 0 ? max(4, ($count / $starMax) * 100) : 0 }}%"></div>
                            </div>
                        </div>
                    @endforeach
                    @if ($starMax === 0)
                        <p class="text-sm text-gray-500">{{ __('No reviews in this period.') }}</p>
                    @endif
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="risk-distribution">
                <h2 class="font-semibold text-gray-950 dark:text-white">{{ __('Risk Distribution') }}</h2>
                <p class="text-sm text-gray-500">{{ __('Latest review intelligence risk alerts by level.') }}</p>
                <div class="mt-4 space-y-3">
                    @forelse ($data['risk_distribution'] as $severity => $count)
                        <div>
                            <div class="mb-1 flex justify-between text-sm">
                                <span>{{ str($severity)->headline() }}</span>
                                <span>{{ $count }}</span>
                            </div>
                            <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                <div class="h-2 rounded-full bg-red-500" style="width: {{ $riskMax > 0 ? max(4, ($count / $riskMax) * 100) : 0 }}%"></div>
                            </div>
                        </div>
                    @empty
                        <p class="text-sm text-gray-500">{{ __('No risk alerts in this period.') }}</p>
                    @endforelse
                </div>
            </div>
        </section>

        <section
            class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900"
            x-data="{ columns: { pending: true, profile: true, sync: false, source: false } }"
        >
            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                <div>
                    <h2 class="font-semibold text-gray-950 dark:text-white">{{ __('Location Ranking') }}</h2>
                    <p class="text-sm text-gray-500">{{ __('Sorted by reviews, then high-risk alerts, then lower average rating for attention.') }}</p>
                </div>
                <div class="flex flex-wrap gap-2 text-sm">
                    <label class="inline-flex items-center gap-2 rounded-md border border-gray-200 px-2 py-1 dark:border-gray-700"><input type="checkbox" x-model="columns.pending" /> {{ __('Pending') }}</label>
                    <label class="inline-flex items-center gap-2 rounded-md border border-gray-200 px-2 py-1 dark:border-gray-700"><input type="checkbox" x-model="columns.profile" /> {{ __('Business Profile') }}</label>
                    <label class="inline-flex items-center gap-2 rounded-md border border-gray-200 px-2 py-1 dark:border-gray-700"><input type="checkbox" x-model="columns.sync" /> {{ __('Sync Dates') }}</label>
                    <label class="inline-flex items-center gap-2 rounded-md border border-gray-200 px-2 py-1 dark:border-gray-700"><input type="checkbox" x-model="columns.source" /> {{ __('Source') }}</label>
                </div>
            </div>

            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm" data-location-ranking-grid>
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <th class="py-2 pr-3">{{ __('Location') }}</th>
                            <th class="py-2 pr-3" title="{{ __('Local average rating for the selected scope.') }}">{{ __('Avg Rating') }}</th>
                            <th class="py-2 pr-3">{{ __('Reviews') }}</th>
                            <th class="py-2 pr-3">{{ __('New Reviews') }}</th>
                            <th class="py-2 pr-3" title="{{ __('Reviews with no owner answer or reply.') }}">{{ __('Unanswered') }}</th>
                            <th class="py-2 pr-3" x-show="columns.pending" title="{{ __('Drafts still waiting for review or approval.') }}">{{ __('Pending Drafts') }}</th>
                            <th class="py-2 pr-3" title="{{ __('Open high and critical risk alerts.') }}">{{ __('High Risk') }}</th>
                            <th class="py-2 pr-3" x-show="columns.profile" title="{{ __('Latest synced Google Business Profile snapshot rating.') }}">{{ __('Business Profile Rating') }}</th>
                            <th class="py-2 pr-3" x-show="columns.profile">{{ __('Business Profile Review Count') }}</th>
                            <th class="py-2 pr-3" x-show="columns.sync">{{ __('Last Review Sync') }}</th>
                            <th class="py-2 pr-3" x-show="columns.sync">{{ __('Last Business Profile Sync') }}</th>
                            <th class="py-2 pr-3" x-show="columns.source">{{ __('Source') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($data['locations'] as $location)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-3 font-medium text-gray-950 dark:text-white">{{ $location['location'] }}</td>
                                <td class="py-2 pr-3">{{ number_format((float) $location['average_rating'], 2) }}</td>
                                <td class="py-2 pr-3">{{ $location['review_count'] }}</td>
                                <td class="py-2 pr-3">{{ $location['new_reviews'] }}</td>
                                <td class="py-2 pr-3">{{ $location['unanswered_count'] }}</td>
                                <td class="py-2 pr-3" x-show="columns.pending">{{ $location['pending_drafts_count'] }}</td>
                                <td class="py-2 pr-3">{{ $location['high_risk_count'] }}</td>
                                <td class="py-2 pr-3" x-show="columns.profile">{{ $location['profile_rating'] ?? __('Not available') }}</td>
                                <td class="py-2 pr-3" x-show="columns.profile">{{ $location['profile_review_count'] ?? __('Not available') }}</td>
                                <td class="py-2 pr-3" x-show="columns.sync">{{ $location['last_review_sync'] ? \Illuminate\Support\Carbon::parse($location['last_review_sync'])->toDateTimeString() : __('Not available') }}</td>
                                <td class="py-2 pr-3" x-show="columns.sync">{{ $location['last_business_profile_sync'] ? \Illuminate\Support\Carbon::parse($location['last_business_profile_sync'])->toDateTimeString() : __('Not available') }}</td>
                                <td class="py-2 pr-3" x-show="columns.source">{{ $location['source'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="py-3 text-gray-500" colspan="12">{{ __('No reviews synced yet. Add a location, connect the profile, then run Sync Reviews Now or wait for monitoring.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
