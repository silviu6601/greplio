<x-filament-panels::page>
    @php
        $data = $this->overviewData();
        $onboarding = $this->onboardingChecklist();
        $atRiskScorecards = $this->atRiskLocationScorecards();
        $stats = $data['stats'];
        $metadata = $data['metadata'];
        $activity = $data['review_activity_over_time'];
        $locationRows = $data['locations'];
        $ratingDistribution = $data['rating_distribution'];
        $riskDistribution = $data['risk_distribution'];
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
        $activityPoints = collect($activity)
            ->map(fn (array $row, int $index): string => round($xFor($index, count($activity)), 2).','.round($yFor((int) $row['review_count'], max(1, $activityMax)), 2))
            ->implode(' ');
        $profileStatusLabel = match ($stats['profile_sync_status']) {
            'synced' => __('Synced'),
            'needs_attention' => __('Needs attention'),
            'no_locations' => __('No locations'),
            default => __('Waiting for sync'),
        };
        $kpiCards = [
            [
                'label' => __('Google rating'),
                'value' => $stats['canonical_average_rating'] === null ? __('Waiting for Business Profile sync') : number_format((float) $stats['canonical_average_rating'], 2),
                'subtitle' => __('From latest Business Profile sync'),
                'source' => __('Business Profile snapshot'),
                'tooltip' => __('Uses the latest synced Google Business Profile rating, not only recently imported reviews.'),
            ],
            [
                'label' => __('Google total reviews'),
                'value' => $metadata['data_source'] === 'no_data' ? __('Waiting for sync') : number_format((int) $stats['canonical_total_reviews']),
                'subtitle' => __('From latest Business Profile sync'),
                'source' => __('Business Profile snapshot'),
                'tooltip' => __('Uses the total review count from the latest Business Profile sync.'),
            ],
            ['label' => __('New reviews'), 'value' => $stats['new_reviews_in_period'], 'subtitle' => __('Synced during selected period'), 'source' => __('Synced reviews'), 'tooltip' => __('Reviews imported during the selected period.')],
            ['label' => __('Unanswered reviews'), 'value' => $stats['unanswered_reviews'], 'subtitle' => __('Needs owner response'), 'source' => __('Synced reviews'), 'tooltip' => __('Reviews without an owner response in synced data.')],
            ['label' => __('Open risk alerts'), 'value' => $stats['open_risk_alerts'], 'subtitle' => __('Needs fast attention'), 'source' => __('Synced reviews'), 'tooltip' => __('Reviews or issues that may need fast attention.')],
            ['label' => __('Pending reply drafts'), 'value' => $stats['pending_reply_drafts'], 'subtitle' => __('Requires human review'), 'source' => __('Draft'), 'tooltip' => __('AI-assisted drafts waiting for human review.')],
            ['label' => __('Open staff tasks'), 'value' => $stats['open_staff_tasks'], 'subtitle' => __('Assigned follow-up work'), 'source' => __('Staff tasks'), 'tooltip' => __('Tasks appear when Greplio finds follow-up work or when your team creates tasks.')],
            ['label' => __('Profile sync status'), 'value' => $profileStatusLabel, 'subtitle' => __('Official profile data'), 'source' => __('Business Profile snapshot'), 'tooltip' => __('Shows whether profile data was imported successfully.')],
        ];
        $largestProfileReviews = max(collect($locationRows)->pluck('profile_review_count')->filter()->all() ?: [0]);
        $locationChartRows = collect($locationRows)->filter(fn (array $location): bool => $location['profile_review_count'] !== null && (int) $location['profile_review_count'] > 0)->take(10)->values();
        $locationChartWidth = 720;
        $locationRowHeight = 34;
        $locationChartHeight = max(120, ($locationChartRows->count() * $locationRowHeight) + 42);
        $locationPlotLeft = 190;
        $locationPlotRight = 54;
        $locationPlotTop = 18;
        $locationPlotWidth = $locationChartWidth - $locationPlotLeft - $locationPlotRight;
        $ratingDistributionTotal = array_sum($ratingDistribution);
        $riskDistributionTotal = array_sum($riskDistribution);
        $ratingDistributionRows = collect($ratingDistribution)->filter(fn (int $count): bool => $count > 0);
        $riskDistributionRows = collect($riskDistribution)->filter(fn (int $count): bool => $count > 0);
        $ratingDistributionColors = [1 => '#dc2626', 2 => '#f97316', 3 => '#eab308', 4 => '#14b8a6', 5 => '#0f766e'];
        $riskDistributionColors = ['low' => '#14b8a6', 'medium' => '#eab308', 'high' => '#f97316', 'critical' => '#dc2626'];
        $donutCircumference = 263.89;
        $onboardingProgressPercent = $onboarding === null ? 0 : max(0, min(100, (int) $onboarding['percent']));
        $nextSetupItem = $onboarding['next'][0] ?? null;
    @endphp

    <div class="space-y-6">
        <nav class="flex flex-wrap gap-2 text-sm" aria-label="{{ __('Overview sections') }}" data-overview-sections>
            <a href="#performance" class="rounded-md bg-teal-50 px-3 py-1.5 font-medium text-teal-700 ring-1 ring-teal-600/20 dark:bg-teal-500/10 dark:text-teal-200 dark:ring-teal-400/20">{{ __('Performance') }}</a>
            <a href="#reviews" class="rounded-md bg-gray-50 px-3 py-1.5 font-medium text-gray-700 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-200 dark:ring-gray-800">{{ __('Reviews') }}</a>
            <a href="#sources-profile" class="rounded-md bg-gray-50 px-3 py-1.5 font-medium text-gray-700 ring-1 ring-gray-200 dark:bg-gray-900 dark:text-gray-200 dark:ring-gray-800">{{ __('Sources / Profile') }}</a>
        </nav>

        <section class="grid gap-4 xl:grid-cols-3">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Welcome') }}</p>
                <h2 class="mt-1 text-lg font-semibold text-gray-950 dark:text-white">{{ __('What needs attention today?') }}</h2>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Greplio monitors your accessible locations, surfaces review risks, prepares draft replies, and keeps profile growth work visible.') }}
                </p>
                @if ($metadata['data_source'] === 'no_data')
                    <p class="mt-3 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 ring-1 ring-amber-700/10 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20">
                        {{ __('Connect or sync a Google Business Profile to show rating and total review count.') }}
                    </p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-greplio-dashboard-start-here>
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Getting started') }}</p>
                <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Finish setting up Greplio') }}</h2>
                @if ($onboarding !== null)
                    <div class="mt-3 flex items-center justify-between text-sm text-gray-600 dark:text-gray-300">
                        <span>{{ __('Setup progress') }}</span>
                        <span>{{ __(':completed of :total complete', ['completed' => $onboarding['completed'], 'total' => $onboarding['total']]) }} / {{ $onboardingProgressPercent }}%</span>
                    </div>
                    <div class="mt-2 h-2 rounded-full bg-gray-100 dark:bg-gray-800" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $onboardingProgressPercent }}" data-dashboard-setup-progress="{{ $onboardingProgressPercent }}">
                        <div class="h-2 rounded-full bg-teal-600" style="width: {{ $onboardingProgressPercent }}%; min-width: {{ $onboardingProgressPercent > 0 && $onboardingProgressPercent < 100 ? '0.5rem' : '0' }}"></div>
                    </div>
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">
                        @if (($nextSetupItem['key'] ?? null) === 'google_profile')
                            {{ __('Next: Connect or sync your Google Business Profile') }}
                        @elseif ($nextSetupItem !== null)
                            {{ __('Next: :step', ['step' => $nextSetupItem['title']]) }}
                        @else
                            {{ __('Setup complete. Review your dashboard, tasks, and reports.') }}
                        @endif
                    </p>
                @else
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ __('Greplio is starting monitoring after locations are connected.') }}</p>
                @endif
                <a href="{{ \App\Filament\Dashboard\Pages\SetupGreplio::getUrl() }}" class="mt-4 inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                    {{ __('Open setup guide') }}
                </a>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-what-needs-attention>
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('What needs attention') }}</p>
                <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Action queue') }}</h2>
                <div class="mt-3 space-y-2">
                    @forelse ($data['what_needs_attention'] as $item)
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
        </section>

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
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $scorecard['location_name'] }}</div>
                                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Score :score', ['score' => $scorecard['score']]) }}</div>
                                </div>
                                <span class="shrink-0 rounded-full bg-amber-50 px-2 py-1 text-xs font-medium text-amber-700 ring-1 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20">
                                    {{ __($scorecard['health_label']) }}
                                </span>
                            </div>
                            <dl class="mt-3 grid grid-cols-2 gap-2 text-xs">
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Open risk') }}</dt>
                                    <dd class="font-medium text-gray-950 dark:text-white">{{ $scorecard['metrics']['risky_reviews_open'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Overdue tasks') }}</dt>
                                    <dd class="font-medium text-gray-950 dark:text-white">{{ $scorecard['metrics']['overdue_tasks'] }}</dd>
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
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Date range affects activity, new reviews, trends, alerts, tasks, and recent review lists. It does not change the current Google rating or total Google reviews unless historical profile snapshots are explicitly shown.') }}
            </p>
        </section>

        <section id="performance" class="grid gap-4 md:grid-cols-2 xl:grid-cols-4" data-overview-kpi-cards>
            @foreach ($kpiCards as $card)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" title="{{ $card['tooltip'] }}">
                    <div class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ $card['label'] }}</div>
                    <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</div>
                    <div class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $card['subtitle'] }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $card['source']]) }}</div>
                </div>
            @endforeach
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="review-trend-line" data-chart-type="line">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Reviews over time') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Line chart from synced review rows in the selected period.') }}</p>
                @if ($metadata['enough_trend_data'] && $activityMax > 0)
                    <div class="mt-4 overflow-x-auto">
                        <svg class="min-w-[720px] rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Reviews over time') }}">
                            @foreach ([0, $activityMax] as $tick)
                                @php $tickY = $yFor((int) $tick, max(1, $activityMax)); @endphp
                                <line x1="{{ $plotLeft }}" y1="{{ $tickY }}" x2="{{ $chartWidth - $plotRight }}" y2="{{ $tickY }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" stroke-width="1" />
                                <text x="12" y="{{ $tickY + 4 }}" font-size="11" fill="currentColor" class="text-gray-500">{{ $tick }}</text>
                            @endforeach
                            <polyline fill="none" stroke="#0f766e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $activityPoints }}" />
                            @foreach ($activity as $index => $row)
                                <circle cx="{{ $xFor($index, count($activity)) }}" cy="{{ $yFor((int) $row['review_count'], max(1, $activityMax)) }}" r="3" fill="#0f766e">
                                    <title>{{ $row['label'] }}: {{ __('reviews') }} {{ $row['review_count'] }}</title>
                                </circle>
                            @endforeach
                        </svg>
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('Trends appear after Greplio has multiple days of data.') }}
                    </p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="location-performance-bar" data-chart-type="bar">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Location performance') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Horizontal bar comparison of Google total reviews by location from Business Profile snapshots.') }}</p>
                @if ($locationChartRows->isNotEmpty() && $largestProfileReviews > 0)
                    <div class="mt-4 overflow-x-auto">
                        <svg class="min-w-[720px] rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $locationChartWidth }} {{ $locationChartHeight }}" role="img" aria-label="{{ __('Location performance') }}">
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
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('Location comparisons appear after profile sync completes.') }}
                    </p>
                @endif
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="rating-distribution-donut" data-chart-type="donut">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google rating distribution') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Simple part-to-whole distribution from Business Profile snapshot data when available.') }}</p>
                @if ($metadata['enough_distribution_data'])
                    <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-center">
                        <svg class="h-32 w-32 shrink-0" viewBox="0 0 120 120" role="img" aria-label="{{ __('Google rating distribution') }}">
                            <circle cx="60" cy="60" r="42" fill="none" stroke="currentColor" class="text-gray-100 dark:text-gray-800" stroke-width="18" />
                            @php $ratingOffset = 0; @endphp
                            @foreach ($ratingDistributionRows as $stars => $count)
                                @php
                                    $dash = ($count / max(1, $ratingDistributionTotal)) * $donutCircumference;
                                    $color = $ratingDistributionColors[(int) $stars] ?? '#0f766e';
                                @endphp
                                <circle cx="60" cy="60" r="42" fill="none" stroke="{{ $color }}" stroke-width="18" stroke-dasharray="{{ $dash }} {{ $donutCircumference - $dash }}" stroke-dashoffset="-{{ $ratingOffset }}" stroke-linecap="butt" transform="rotate(-90 60 60)" />
                                @php $ratingOffset += $dash; @endphp
                            @endforeach
                            <text x="60" y="64" text-anchor="middle" font-size="16" font-weight="600" fill="currentColor" class="text-gray-950 dark:text-white">{{ $ratingDistributionTotal }}</text>
                        </svg>
                        <div class="grid flex-1 gap-2 text-sm">
                            @foreach ($ratingDistributionRows as $stars => $count)
                                <div class="flex items-center justify-between gap-3">
                                    <span class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-full" style="background-color: {{ $ratingDistributionColors[(int) $stars] ?? '#0f766e' }}"></span>{{ $stars }} {{ __('star') }}</span>
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $count }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('Rating distribution appears when the profile sync includes distribution data.') }}
                    </p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="alert-severity-distribution" data-chart-type="donut">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Alert severity split') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Simple distribution of open risk alert severity.') }}</p>
                @if ($riskDistributionTotal > 0)
                    <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-center">
                        <svg class="h-32 w-32 shrink-0" viewBox="0 0 120 120" role="img" aria-label="{{ __('Alert severity split') }}">
                            <circle cx="60" cy="60" r="42" fill="none" stroke="currentColor" class="text-gray-100 dark:text-gray-800" stroke-width="18" />
                            @php $riskOffset = 0; @endphp
                            @foreach ($riskDistributionRows as $severity => $count)
                                @php
                                    $dash = ($count / max(1, $riskDistributionTotal)) * $donutCircumference;
                                    $color = $riskDistributionColors[$severity] ?? '#64748b';
                                @endphp
                                <circle cx="60" cy="60" r="42" fill="none" stroke="{{ $color }}" stroke-width="18" stroke-dasharray="{{ $dash }} {{ $donutCircumference - $dash }}" stroke-dashoffset="-{{ $riskOffset }}" stroke-linecap="butt" transform="rotate(-90 60 60)" />
                                @php $riskOffset += $dash; @endphp
                            @endforeach
                            <text x="60" y="64" text-anchor="middle" font-size="16" font-weight="600" fill="currentColor" class="text-gray-950 dark:text-white">{{ $riskDistributionTotal }}</text>
                        </svg>
                        <div class="grid flex-1 gap-2 text-sm">
                            @foreach ($riskDistributionRows as $severity => $count)
                                <div class="flex items-center justify-between gap-3">
                                    <span class="flex items-center gap-2"><span class="h-2.5 w-2.5 rounded-full" style="background-color: {{ $riskDistributionColors[$severity] ?? '#64748b' }}"></span>{{ str($severity)->headline() }}</span>
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $count }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">
                        {{ __('No open risk alerts. Greplio will flag reviews that may need attention.') }}
                    </p>
                @endif
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-seo-opportunity-summary>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('SEO opportunities') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Suggestions are advisory and require review before publishing.') }}</p>
            <dl class="mt-4 grid gap-3 md:grid-cols-3">
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium uppercase text-gray-500">{{ __('Open SEO suggestions') }}</dt>
                    <dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $stats['open_seo_suggestions'] }}</dd>
                </div>
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium uppercase text-gray-500">{{ __('Upcoming SEO opportunities') }}</dt>
                    <dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $stats['upcoming_seo_opportunities'] }}</dd>
                </div>
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium uppercase text-gray-500">{{ __('High priority SEO suggestions') }}</dt>
                    <dd class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $stats['high_priority_seo_suggestions'] }}</dd>
                </div>
            </dl>
        </section>

        <section id="reviews" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-recent-reviews-table>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Recent synced reviews') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Rows come from synced reviews, not the official profile-level aggregate rating.') }}</p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <th class="py-2 pr-3">{{ __('Date') }}</th>
                            <th class="py-2 pr-3">{{ __('Location') }}</th>
                            <th class="py-2 pr-3">{{ __('Rating') }}</th>
                            <th class="py-2 pr-3">{{ __('Review excerpt') }}</th>
                            <th class="py-2 pr-3">{{ __('Status') }}</th>
                            <th class="py-2 pr-3">{{ __('Risk') }}</th>
                            <th class="py-2 pr-3">{{ __('Reply draft status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($data['recent_reviews'] as $review)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-3">{{ $review['reviewed_at'] ? \Illuminate\Support\Carbon::parse($review['reviewed_at'])->toDateString() : __('Unknown') }}</td>
                                <td class="py-2 pr-3">{{ $review['location'] }}</td>
                                <td class="py-2 pr-3">{{ $review['rating'] }}</td>
                                <td class="py-2 pr-3">{{ $review['excerpt'] }}</td>
                                <td class="py-2 pr-3">{{ $review['is_answered'] ? __('Answered') : __('Unanswered') }}</td>
                                <td class="py-2 pr-3">{{ $review['is_risky'] ? __('Needs attention') : __('Normal') }}</td>
                                <td class="py-2 pr-3">{{ __('Drafts require human review') }}</td>
                            </tr>
                        @empty
                            <tr><td class="py-3 text-gray-500" colspan="7">{{ __('Reviews appear after the first review sync completes.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section id="sources-profile" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-location-profile-status-table>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Sources / Profile') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Google only. Profile rating and total reviews come from the latest Business Profile snapshot.') }}</p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm" data-location-ranking-grid>
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <th class="py-2 pr-3">{{ __('Location') }}</th>
                            <th class="py-2 pr-3">{{ __('Profile rating') }}</th>
                            <th class="py-2 pr-3">{{ __('Profile total reviews') }}</th>
                            <th class="py-2 pr-3">{{ __('Last profile sync') }}</th>
                            <th class="py-2 pr-3">{{ __('Last review sync') }}</th>
                            <th class="py-2 pr-3">{{ __('Review link present') }}</th>
                            <th class="py-2 pr-3">{{ __('Profile health/status') }}</th>
                            <th class="py-2 pr-3">{{ __('Open SEO suggestions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($locationRows as $location)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-3 font-medium text-gray-950 dark:text-white">{{ $location['location'] }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_rating'] === null ? __('Waiting for sync') : number_format((float) $location['profile_rating'], 2) }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_review_count'] ?? __('Waiting for sync') }}</td>
                                <td class="py-2 pr-3">{{ $location['last_profile_snapshot_at'] ? \Illuminate\Support\Carbon::parse($location['last_profile_snapshot_at'])->toDateTimeString() : __('Waiting for sync') }}</td>
                                <td class="py-2 pr-3">{{ $location['last_review_sync'] ? \Illuminate\Support\Carbon::parse($location['last_review_sync'])->toDateTimeString() : __('Reviews appear after review sync completes.') }}</td>
                                <td class="py-2 pr-3">{{ $location['review_link_present'] ? __('Yes') : __('No') }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_status'] }}</td>
                                <td class="py-2 pr-3">{{ $location['open_seo_suggestions'] }} <span class="text-xs text-gray-500">{{ __('Advisory') }}</span></td>
                            </tr>
                        @empty
                            <tr><td class="py-3 text-gray-500" colspan="8">{{ __('Waiting for first Business Profile sync.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900 dark:border-blue-900/60 dark:bg-blue-950/40 dark:text-blue-100" data-data-source-legend>
            <h2 class="font-semibold">{{ __('Data-source legend') }}</h2>
            <div class="mt-2 grid gap-2 md:grid-cols-2">
                <p>{{ __('Business Profile snapshot = official profile-level rating/count from sync.') }}</p>
                <p>{{ __('Synced reviews = recent imported review rows.') }}</p>
                <p>{{ __('Waiting for sync = data is still being imported.') }}</p>
                <p>{{ __('Advisory = review before publishing. Greplio does not post to Google automatically.') }}</p>
                <p>{{ __('Draft = requires human review. AI replies are drafts requiring human review.') }}</p>
                <p>{{ __('SEO suggestions only. Confirm accuracy before publishing.') }}</p>
            </div>
        </section>
    </div>
</x-filament-panels::page>
