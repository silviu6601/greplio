<x-filament-panels::page>
    @php
        $data = $this->overviewData();
        $dashboardOnboarding = $this->dashboardOnboarding();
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
            'synced' => __('Google monitoring: Synced'),
            'needs_attention' => __('Needs attention'),
            'no_locations' => __('No locations'),
            default => __('Google monitoring: Waiting'),
        };
        $kpiCards = [
            [
                'label' => __('Google rating'),
                'value' => $stats['canonical_average_rating'] === null ? __('Waiting for Google profile data') : number_format((float) $stats['canonical_average_rating'], 2),
                'subtitle' => __('Official Google rating'),
                'source' => __('latest Google profile data'),
                'tooltip' => __('Google profile data provides the official Google rating and total reviews.'),
            ],
            [
                'label' => __('Google total reviews'),
                'value' => $metadata['data_source'] === 'no_data' ? __('Waiting for Google profile data') : number_format((int) $stats['canonical_total_reviews']),
                'subtitle' => __('Official Google total'),
                'source' => __('latest Google profile data'),
                'tooltip' => __('Google profile data provides the official Google rating and total reviews.'),
            ],
            ['label' => __('New this week'), 'value' => $stats['new_reviews_in_period'], 'subtitle' => __('Reviews synced this week'), 'source' => __('Synced reviews'), 'tooltip' => __('Synced reviews = recent imported review rows.')],
            ['label' => __('Unanswered'), 'value' => $stats['unanswered_reviews'], 'subtitle' => __('Needs owner response'), 'source' => __('Synced reviews'), 'tooltip' => __('Synced reviews = recent imported review rows.')],
            ['label' => __('Open risk alerts'), 'value' => $stats['open_risk_alerts'], 'subtitle' => __('Needs fast attention'), 'source' => __('Synced reviews'), 'tooltip' => __('Synced reviews = recent imported review rows.')],
            ['label' => __('Pending reply drafts'), 'value' => $stats['pending_reply_drafts'], 'subtitle' => __('Requires human review'), 'source' => __('Drafts'), 'tooltip' => __('Drafts = AI-assisted and require human review.')],
            ['label' => __('Open staff tasks'), 'value' => $stats['open_staff_tasks'], 'subtitle' => __('Assigned follow-up work'), 'source' => __('Staff tasks'), 'tooltip' => __('Tasks appear when Greplio finds follow-up work or when your team creates tasks.')],
            ['label' => __('Google monitoring status'), 'value' => $profileStatusLabel, 'subtitle' => __('Google profile data'), 'source' => __('latest Google profile data'), 'tooltip' => __('Shows whether Google profile data was imported successfully.')],
            ['label' => __('Total QR scans'), 'value' => number_format((int) ($stats['qr_total_scans'] ?? 0)), 'subtitle' => __('Across all locations'), 'source' => __('QR review assets'), 'tooltip' => __('Cumulative scan count from all review request QR assets.')],
            ['label' => __('Locations with QR scans'), 'value' => ($stats['qr_locations_with_scans'] ?? 0).' / '.count($locationRows), 'subtitle' => __('Locations with at least one QR scan'), 'source' => __('QR review assets'), 'tooltip' => __('Number of locations that have received at least one QR scan.')],
            ['label' => __('Review requests sent'), 'value' => number_format((int) ($stats['review_requests_total_sent'] ?? 0)), 'subtitle' => __('Total review requests sent from Greplio'), 'source' => __('Review request campaigns'), 'tooltip' => __('Cumulative sent count across all review request campaigns.')],
            ['label' => __('Locations with requests'), 'value' => ($stats['review_requests_locations_with'] ?? 0).' / '.count($locationRows), 'subtitle' => __('Locations with review request campaigns'), 'source' => __('Review request campaigns'), 'tooltip' => __('Number of locations that have sent at least one review request campaign.'),],
        ];
        $largestProfileReviews = max(collect($locationRows)->pluck('profile_review_count')->filter()->all() ?: [0]);
        $ratingDistributionTotal = array_sum($ratingDistribution);
        $riskDistributionTotal = array_sum($riskDistribution);
        $onboardingProgressPercent = $dashboardOnboarding === null ? 0 : max(0, min(100, (int) $dashboardOnboarding['percent']));
        $setupStarted = $dashboardOnboarding !== null && $dashboardOnboarding['completed'] > 0;
        $setupComplete = (bool) ($dashboardOnboarding['complete'] ?? false);
        $hasLocations = count($locationRows) > 0;
        $primarySetupUrl = $this->primarySetupUrl($dashboardOnboarding);
        $primarySetupLabel = $this->primarySetupLabel($dashboardOnboarding);
    @endphp

    <div class="space-y-6 pt-2" data-dashboard-content>
        <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm ring-1 ring-gray-950/5 dark:border-gray-800 dark:bg-gray-900 dark:ring-white/10" data-greplio-dashboard-start-here data-greplio-getting-started-full-width>
            <div class="flex flex-col gap-6 xl:flex-row xl:items-start xl:justify-between">
                <div class="flex gap-4">
                    <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg {{ $setupComplete ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20' }} ring-1" data-attention-icon>
                        <x-filament::icon :icon="$setupComplete ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle'" class="h-6 w-6" />
                    </div>
                    <div class="min-w-0">
                        <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $setupComplete ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20' }} ring-1">
                            {{ $setupComplete ? __('Monitoring ready') : __('Setup required') }}
                        </span>
                        <h2 class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $hasLocations ? __('Manage Locations') : __('Add Location') }}</h2>
                        <p class="mt-2 max-w-3xl text-sm text-gray-700 dark:text-gray-300">
                            {{ $hasLocations ? __('Monitor, edit, and review location setup, status, and performance across your workspace.') : __('Choose the location you want Greplio to monitor. Greplio uses Google profile data for the official rating and total review count.') }}
                        </p>

                        @if ($dashboardOnboarding['role_notice'] ?? null)
                            <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-700 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-300 dark:ring-gray-800">{{ $dashboardOnboarding['role_notice'] }}</p>
                        @else
                            <div class="mt-4 flex flex-wrap items-center gap-3">
                                <a href="{{ $primarySetupUrl }}" class="inline-flex items-center gap-2 rounded-md bg-teal-700 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400" data-primary-onboarding-cta>
                                    <x-filament::icon icon="heroicon-o-link" class="h-4 w-4" />
                                    {{ $primarySetupLabel }}
                                </a>
                                <a href="{{ \App\Filament\Dashboard\Pages\SetupGreplio::getUrl() }}" class="inline-flex items-center rounded-md border border-gray-200 bg-white px-4 py-2.5 text-sm font-medium text-gray-800 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-100 dark:hover:bg-gray-800">
                                    {{ __('View setup guide') }}
                                </a>
                            </div>
                        @endif

                        <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ __('Most teams finish setup in a few minutes.') }}</p>
                    </div>
                </div>

                <div class="w-full rounded-lg bg-gray-50 p-4 text-sm text-gray-700 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-200 dark:ring-gray-800 xl:w-80">
                    @if ($dashboardOnboarding !== null)
                        <div class="flex items-center justify-between gap-3">
                            <span class="font-medium">{{ __('Setup progress') }}</span>
                            <span>{{ __(':completed of :total complete', ['completed' => $dashboardOnboarding['completed'], 'total' => $dashboardOnboarding['total']]) }} / {{ $onboardingProgressPercent }}%</span>
                        </div>
                        <div class="mt-2 h-2 rounded-full bg-white ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $onboardingProgressPercent }}" data-dashboard-setup-progress="{{ $onboardingProgressPercent }}">
                            <div class="h-2 rounded-full bg-teal-600" style="width: {{ $onboardingProgressPercent }}%; min-width: {{ $onboardingProgressPercent > 0 && $onboardingProgressPercent < 100 ? '0.5rem' : '0' }}"></div>
                        </div>
                        <div class="mt-3 font-medium text-gray-950 dark:text-white">{{ __('Next: :step', ['step' => $dashboardOnboarding['next_label']]) }}</div>
                    @else
                        <div class="font-medium">{{ __('Setup progress: waiting for workspace access') }}</div>
                    @endif
                </div>
            </div>

            @if ($dashboardOnboarding !== null)
                <div class="mt-6 border-t border-gray-200 pt-4 dark:border-gray-800">
                    <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Setup path') }}</p>
                    <ol class="mt-3 grid gap-2 md:grid-cols-2 xl:grid-cols-6" data-setup-stepper>
                    @foreach ($dashboardOnboarding['steps'] as $step)
                        <li class="rounded-md px-2 py-2 {{ $step['current'] ? 'bg-teal-50 ring-1 ring-teal-200 dark:bg-teal-500/10 dark:ring-teal-400/20' : '' }}" title="{{ $step['helper'] }}" data-setup-step-status="{{ $step['completed'] ? 'complete' : ($step['current'] ? 'next' : 'pending') }}">
                            <div class="flex items-start gap-2">
                                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-semibold {{ $step['completed'] ? 'bg-emerald-600 text-white' : ($step['current'] ? 'bg-teal-600 text-white' : 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400') }}">{{ $step['number'] }}</span>
                                <div class="min-w-0 space-y-1">
                                    <div class="flex items-center gap-2">
                                        <x-filament::icon :icon="$step['icon']" class="h-4 w-4 {{ $step['current'] ? 'text-teal-700 dark:text-teal-300' : 'text-gray-400' }}" />
                                        <div class="text-sm font-medium {{ $step['current'] ? 'text-teal-900 dark:text-teal-100' : 'text-gray-800 dark:text-gray-200' }}">{{ $step['label'] }}</div>
                                    </div>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $step['helper'] }}</p>
                                    <div class="flex flex-wrap gap-1.5">
                                        <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $step['completed'] ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20' : ($step['current'] ? 'bg-teal-50 text-teal-700 ring-teal-600/20 dark:bg-teal-500/10 dark:text-teal-200 dark:ring-teal-400/20' : 'bg-gray-50 text-gray-600 ring-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700') }} ring-1">
                                            {{ $step['completed'] ? __('Complete') : ($step['current'] ? __('Next step') : __('Pending')) }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </li>
                    @endforeach
                    </ol>
                </div>
            @else
                <p class="mt-5 rounded-md bg-white px-3 py-2 text-sm text-gray-700 ring-1 ring-amber-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-amber-400/20">
                    {{ __('Greplio starts working after setup begins.') }}
                </p>
            @endif

            @if (! ($dashboardOnboarding['role_notice'] ?? null) && ! $setupStarted)
                <p class="mt-4 rounded-md bg-teal-50 px-3 py-2 text-sm text-teal-800 ring-1 ring-teal-700/10 dark:bg-teal-500/10 dark:text-teal-200 dark:ring-teal-400/20">
                    {{ __('Your dashboard will populate after the first location is added and Google monitoring starts.') }}
                </p>
            @endif
        </section>

        <section class="space-y-3" data-overview-kpi-cards>
            @if (! $setupStarted)
                <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                    {{ __('Your metrics will appear after your location is added and Google profile data is imported.') }}
                </p>
            @endif
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                @foreach ($kpiCards as $card)
                    <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" title="{{ $card['tooltip'] }}">
                        <div class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ $card['label'] }}</div>
                        <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</div>
                        <div class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $card['subtitle'] }}</div>
                        <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $card['source']]) }}</div>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="grid gap-4 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-what-needs-attention>
                <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('What needs attention') }}</p>
                <h2 class="mt-1 text-base font-semibold text-gray-950 dark:text-white">{{ __('Action queue') }}</h2>
                <div class="mt-3 space-y-2">
                    @if (! $setupStarted)
                        <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                            {{ __('No action queue yet. Greplio will surface risks after reviews sync.') }}
                        </p>
                    @else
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
                    @endif
                </div>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-recent-reviews-table>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Recent activity') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Rows come from synced reviews, not the official profile-level aggregate rating.') }}</p>
                <div class="mt-4 overflow-x-auto">
                    @if (! $setupStarted)
                        <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                            {{ __('Recent activity appears after monitoring starts.') }}
                        </p>
                    @else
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
                    @endif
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
                            <polyline fill="none" stroke="currentColor" class="text-teal-700 dark:text-teal-400" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $activityPoints }}" />
                            @foreach ($activity as $index => $row)
                                <circle cx="{{ $xFor($index, count($activity)) }}" cy="{{ $yFor((int) $row['review_count'], max(1, $activityMax)) }}" r="3" fill="currentColor" class="text-teal-700 dark:text-teal-400">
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
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Horizontal bar comparison of Google total reviews by location from the latest Google profile data.') }}</p>
                <div class="mt-4 space-y-3">
                    @forelse ($locationRows as $location)
                        <div>
                            <div class="mb-1 flex justify-between gap-3 text-sm">
                                <span class="truncate text-gray-700 dark:text-gray-200">{{ $location['location'] }}</span>
                                <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ $location['profile_review_count'] ?? __('Waiting for Google profile data') }}</span>
                            </div>
                            <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                <div class="h-2 rounded-full bg-teal-600" style="width: {{ $largestProfileReviews > 0 && $location['profile_review_count'] !== null ? max(4, ((int) $location['profile_review_count'] / $largestProfileReviews) * 100) : 0 }}%"></div>
                            </div>
                        </div>
                    @empty
                        <p class="text-sm text-gray-500">{{ __('Connect a location to compare performance.') }}</p>
                    @endforelse
                </div>
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-qr-scan-top-locations>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Top locations by QR scans') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Cumulative QR scan counts from review request assets.') }}</p>
            @php $qrScanMetrics = $data['qr_scan_metrics'] ?? []; $topLocations = $qrScanMetrics['qr_top_scanned_locations'] ?? []; @endphp
            <div class="mt-4">
                @if (empty($topLocations))
                    <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('No QR scans recorded yet. Place QR signs at front desks and tables to start collecting scans.') }}
                    </p>
                @else
                    <div class="space-y-3">
                        @foreach ($topLocations as $topLocation)
                            <div>
                                <div class="mb-1 flex justify-between gap-3 text-sm">
                                    <span class="truncate text-gray-700 dark:text-gray-200">{{ $topLocation['location_name'] }}</span>
                                    <span class="shrink-0 font-medium text-gray-950 dark:text-white">{{ number_format((int) $topLocation['qr_total_scans']) }} {{ __('scans') }}</span>
                                </div>
                                <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                    @php $maxScans = max(collect($topLocations)->pluck('qr_total_scans')->all() ?: [0]); @endphp
                                    <div class="h-2 rounded-full bg-teal-600" style="width: {{ $maxScans > 0 ? max(4, ((int) $topLocation['qr_total_scans'] / $maxScans) * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-review-request-top-locations>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Top locations by review requests') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Cumulative sent counts from review request campaigns.') }}</p>
            @php $rrMetrics = $data['review_request_metrics'] ?? []; $topRequestLocs = $rrMetrics['review_requests_top_locations'] ?? []; @endphp
            <div class="mt-4">
                @if (empty($topRequestLocs))
                    <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('No review requests sent yet. Create a campaign to start asking for reviews.') }}
                    </p>
                @else
                    <div class="space-y-3">
                        @foreach ($topRequestLocs as $topReqLoc)
                            <div>
                                <div class="mb-1 flex justify-between gap-3 text-sm">
                                    <span class="truncate text-gray-700 dark:text-gray-200">{{ $topReqLoc['location_name'] }}</span>
                                    <span class="shrink-0 font-medium text-gray-950 dark:text-white">{{ number_format((int) $topReqLoc['total_sent']) }} {{ __('sent') }}</span>
                                </div>
                                <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                    @php $maxReqSent = max(collect($topRequestLocs)->pluck('total_sent')->all() ?: [0]); @endphp
                                    <div class="h-2 rounded-full bg-blue-600" style="width: {{ $maxReqSent > 0 ? max(4, ((int) $topReqLoc['total_sent'] / $maxReqSent) * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        <section class="grid gap-6 xl:grid-cols-2">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="rating-distribution-donut" data-chart-type="donut">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google rating distribution') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Simple part-to-whole distribution from Google profile data when available.') }}</p>
                @if ($metadata['enough_distribution_data'])
                    <div class="mt-4 space-y-3">
                        @foreach ($ratingDistribution as $stars => $count)
                            <div>
                                <div class="mb-1 flex justify-between text-sm">
                                    <span>{{ $stars }} {{ __('star') }}</span>
                                    <span>{{ $count }}</span>
                                </div>
                                <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                    <div class="h-2 rounded-full bg-yellow-500" style="width: {{ $ratingDistributionTotal > 0 ? max(4, ($count / $ratingDistributionTotal) * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                        {{ __('Rating distribution appears when Google profile data includes distribution data.') }}
                    </p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-overview-chart="alert-severity-distribution" data-chart-type="donut">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Alert severity split') }}</h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Simple distribution of open risk alert severity.') }}</p>
                @if ($riskDistributionTotal > 0)
                    <div class="mt-4 space-y-3">
                        @foreach ($riskDistribution as $severity => $count)
                            <div>
                                <div class="mb-1 flex justify-between text-sm">
                                    <span>{{ str($severity)->headline() }}</span>
                                    <span>{{ $count }}</span>
                                </div>
                                <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                    <div class="h-2 rounded-full bg-red-500" style="width: {{ max(4, ($count / $riskDistributionTotal) * 100) }}%"></div>
                                </div>
                            </div>
                        @endforeach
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

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-location-profile-status-table>
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Latest Google profile data') }}</h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Google rating and total reviews come from the latest Google profile data.') }}</p>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm" data-location-ranking-grid>
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <th class="py-2 pr-3">{{ __('Location') }}</th>
                            <th class="py-2 pr-3">{{ __('Google rating') }}</th>
                            <th class="py-2 pr-3">{{ __('Google total reviews') }}</th>
                            <th class="py-2 pr-3">{{ __('Last updated') }}</th>
                            <th class="py-2 pr-3">{{ __('Review monitoring') }}</th>
                            <th class="py-2 pr-3">{{ __('Review link present') }}</th>
                            <th class="py-2 pr-3">{{ __('Google monitoring status') }}</th>
                            <th class="py-2 pr-3">{{ __('Open SEO suggestions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($locationRows as $location)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-3 font-medium text-gray-950 dark:text-white">{{ $location['location'] }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_rating'] === null ? __('Waiting for Google profile data') : number_format((float) $location['profile_rating'], 2) }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_review_count'] ?? __('Waiting for Google profile data') }}</td>
                                <td class="py-2 pr-3">{{ $location['last_profile_snapshot_at'] ? \Illuminate\Support\Carbon::parse($location['last_profile_snapshot_at'])->toDateTimeString() : __('Waiting for Google profile data') }}</td>
                                <td class="py-2 pr-3">{{ $location['last_review_sync'] ? \Illuminate\Support\Carbon::parse($location['last_review_sync'])->toDateTimeString() : __('Reviews appear after review sync completes.') }}</td>
                                <td class="py-2 pr-3">{{ $location['review_link_present'] ? __('Yes') : __('No') }}</td>
                                <td class="py-2 pr-3">{{ $location['profile_status'] }}</td>
                                <td class="py-2 pr-3">{{ $location['open_seo_suggestions'] }} <span class="text-xs text-gray-500">{{ __('Advisory') }}</span></td>
                            </tr>
                        @empty
                            <tr><td class="py-3 text-gray-500" colspan="8">{{ __('Waiting for Google profile data.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900 dark:border-blue-900/60 dark:bg-blue-950/40 dark:text-blue-100" data-data-source-legend>
            <h2 class="font-semibold">{{ __('Data-source legend') }}</h2>
            <div class="mt-2 grid gap-2 md:grid-cols-2">
                <p>{{ __('Google profile data = official Google rating and total review count.') }}</p>
                <p>{{ __('Synced reviews = recent imported review rows.') }}</p>
                <p>{{ __('Waiting for Google profile data = data is still being imported.') }}</p>
                <p>{{ __('Advisory = review before publishing. Greplio does not post to Google automatically.') }}</p>
                <p>{{ __('Draft = requires human review. AI replies are drafts requiring human review.') }}</p>
                <p>{{ __('SEO suggestions only. Confirm accuracy before publishing.') }}</p>
            </div>
        </section>
    </div>
</x-filament-panels::page>
