<x-filament-panels::page>
    @php
        $data = $this->reviewsData();
        $stats = $data['stats'] ?? [];
        $metadata = $data['metadata'] ?? [];
        $activity = $data['review_activity_over_time'] ?? [];
        $locations = $data['locations'] ?? [];
        $ratingDistribution = $data['rating_distribution'] ?? [];
        $riskDistribution = $data['risk_distribution'] ?? [];
        $recentReviews = $data['recent_reviews'] ?? [];
        $needsReplyRows = $this->needsReplyRows();
        $workspaceLinks = collect($this->workspaceLinks())->keyBy('label');
        $chartWidth = 720;
        $chartHeight = 180;
        $plotLeft = 40;
        $plotRight = 18;
        $plotTop = 18;
        $plotBottom = 30;
        $plotWidth = $chartWidth - $plotLeft - $plotRight;
        $plotHeight = $chartHeight - $plotTop - $plotBottom;
        $activityMax = max(collect($activity)->pluck('review_count')->all() ?: [0]);
        $xFor = fn (int $index, int $count): float => $plotLeft + ($count <= 1 ? $plotWidth / 2 : ($index / max(1, $count - 1)) * $plotWidth);
        $yFor = fn (int $value, int $max): float => $plotTop + (($max - $value) / max(1, $max)) * $plotHeight;
        $activityPoints = collect($activity)
            ->map(fn (array $row, int $index): string => round($xFor($index, count($activity)), 2).','.round($yFor((int) $row['review_count'], max(1, $activityMax)), 2))
            ->implode(' ');
        $largestProfileReviews = max(collect($locations)->pluck('profile_review_count')->filter()->all() ?: [0]);
        $ratingDistributionTotal = array_sum($ratingDistribution);
        $riskDistributionTotal = array_sum($riskDistribution);
        $summaryCards = [
            [
                'label' => __('Average Google rating'),
                'value' => ($stats['canonical_average_rating'] ?? null) === null ? __('Waiting for Business Profile sync') : number_format((float) $stats['canonical_average_rating'], 2),
                'source' => __('latest Business Profile snapshot'),
            ],
            [
                'label' => __('Google total reviews'),
                'value' => ($metadata['data_source'] ?? 'no_data') === 'no_data' ? __('Waiting for Business Profile sync') : number_format((int) ($stats['canonical_total_reviews'] ?? 0)),
                'source' => __('latest Business Profile snapshot'),
            ],
            [
                'label' => __('New reviews in selected period'),
                'value' => number_format((int) ($stats['new_reviews_in_period'] ?? 0)),
                'source' => __('synced reviews'),
            ],
            [
                'label' => __('Unanswered reviews'),
                'value' => number_format((int) ($stats['unanswered_reviews'] ?? 0)),
                'source' => __('synced reviews'),
            ],
            [
                'label' => __('Open risk alerts'),
                'value' => number_format((int) ($stats['open_risk_alerts'] ?? 0)),
                'source' => __('synced review analysis'),
            ],
            [
                'label' => __('Pending AI drafts'),
                'value' => number_format((int) ($stats['pending_reply_drafts'] ?? 0)),
                'source' => __('reply drafts'),
            ],
        ];
        $tabs = [
            'performance' => __('Performance'),
            'feed' => __('Feed'),
            'needs-reply' => __('Needs Reply'),
            'ai-drafts' => __('AI Drafts'),
            'risk-alerts' => __('Risk Alerts'),
            'reportable' => __('Reportable'),
        ];
    @endphp

    <div class="space-y-6" data-greplio-reviews-workspace>
        <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="flex flex-col gap-4 xl:flex-row xl:items-start xl:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Reviews') }}</h2>
                    <p class="mt-1 max-w-3xl text-sm text-gray-600 dark:text-gray-300">{{ __('Monitor Google reviews, approve AI drafts, handle risks, and find reviews that need action.') }}</p>
                </div>
                <div class="grid gap-2 sm:grid-cols-3">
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
                </div>
            </div>

            <div class="mt-4">
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="location_id" aria-label="{{ __('Location') }}">
                        <option value="">{{ __('All accessible locations') }}</option>
                        @foreach ($this->locationOptions() as $locationId => $locationName)
                            <option value="{{ $locationId }}">{{ $locationName }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>

            <nav class="mt-5 flex gap-2 overflow-x-auto" aria-label="{{ __('Reviews workspace sections') }}">
                @foreach ($tabs as $anchor => $label)
                    <a href="#{{ $anchor }}" class="shrink-0 rounded-md border border-gray-200 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-950 dark:text-gray-200 dark:hover:bg-gray-800">
                        {{ $label }}
                    </a>
                @endforeach
            </nav>
        </section>

        <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" data-reviews-summary-cards>
            @foreach ($summaryCards as $card)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                    <div class="text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ $card['label'] }}</div>
                    <div class="mt-2 text-2xl font-semibold text-gray-950 dark:text-white">{{ $card['value'] }}</div>
                    <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Source: :source', ['source' => $card['source']]) }}</div>
                </div>
            @endforeach
        </section>

        <section id="performance" class="space-y-4 scroll-mt-20" data-reviews-section="performance">
            <div>
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Performance') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Review trends use synced review rows. Official rating and total review counts use Business Profile snapshots.') }}</p>
            </div>

            <div class="grid gap-4 xl:grid-cols-2">
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-reviews-chart="review-trend-line" data-chart-type="line">
                    <h4 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Reviews over time') }}</h4>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Line chart from synced reviews in the selected period.') }}</p>
                    @if (($metadata['enough_trend_data'] ?? false) && $activityMax > 0)
                        <div class="mt-4 overflow-x-auto">
                            <svg class="min-w-[720px] rounded-md border border-gray-100 bg-gray-50 dark:border-gray-800 dark:bg-gray-950" viewBox="0 0 {{ $chartWidth }} {{ $chartHeight }}" role="img" aria-label="{{ __('Reviews over time') }}">
                                <line x1="{{ $plotLeft }}" y1="{{ $plotTop + $plotHeight }}" x2="{{ $chartWidth - $plotRight }}" y2="{{ $plotTop + $plotHeight }}" stroke="currentColor" class="text-gray-200 dark:text-gray-800" />
                                <polyline fill="none" stroke="#0f766e" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" points="{{ $activityPoints }}" />
                                @foreach ($activity as $index => $row)
                                    <circle cx="{{ $xFor($index, count($activity)) }}" cy="{{ $yFor((int) $row['review_count'], max(1, $activityMax)) }}" r="3" fill="#0f766e">
                                        <title>{{ $row['label'] }}: {{ $row['review_count'] }}</title>
                                    </circle>
                                @endforeach
                            </svg>
                        </div>
                    @else
                        <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Trends appear after Greplio has multiple days of synced reviews.') }}</p>
                    @endif
                </div>

                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-reviews-chart="location-review-counts" data-chart-type="bar">
                    <h4 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Reviews by location') }}</h4>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Horizontal bars use Business Profile snapshot total review counts.') }}</p>
                    <div class="mt-4 space-y-3">
                        @forelse ($locations as $location)
                            <div>
                                <div class="mb-1 flex justify-between gap-3 text-sm">
                                    <span class="truncate text-gray-700 dark:text-gray-200">{{ $location['location'] }}</span>
                                    <span class="shrink-0 text-gray-500 dark:text-gray-400">{{ $location['profile_review_count'] ?? __('Waiting for sync') }}</span>
                                </div>
                                <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                    <div class="h-2 rounded-full bg-teal-600" style="width: {{ $largestProfileReviews > 0 && $location['profile_review_count'] !== null ? max(4, ((int) $location['profile_review_count'] / $largestProfileReviews) * 100) : 0 }}%"></div>
                                </div>
                            </div>
                        @empty
                            <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Connect a location to compare review counts.') }}</p>
                        @endforelse
                    </div>
                </div>

                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-reviews-chart="rating-distribution" data-chart-type="distribution">
                    <h4 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Rating distribution') }}</h4>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Shown only when the Business Profile snapshot includes distribution data.') }}</p>
                    @if ($ratingDistributionTotal > 0)
                        <div class="mt-4 space-y-3">
                            @foreach ($ratingDistribution as $stars => $count)
                                <div>
                                    <div class="mb-1 flex justify-between text-sm"><span>{{ $stars }} {{ __('star') }}</span><span>{{ $count }}</span></div>
                                    <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                        <div class="h-2 rounded-full bg-yellow-500" style="width: {{ max(4, ($count / $ratingDistributionTotal) * 100) }}%"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('Rating distribution appears after the profile sync includes distribution data.') }}</p>
                    @endif
                </div>

                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-reviews-chart="alert-severity-split" data-chart-type="distribution">
                    <h4 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Alert severity split') }}</h4>
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Based on open risk alerts from synced review analysis.') }}</p>
                    @if ($riskDistributionTotal > 0)
                        <div class="mt-4 space-y-3">
                            @foreach ($riskDistribution as $severity => $count)
                                <div>
                                    <div class="mb-1 flex justify-between text-sm"><span>{{ str($severity)->headline() }}</span><span>{{ $count }}</span></div>
                                    <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                                        <div class="h-2 rounded-full bg-red-500" style="width: {{ max(4, ($count / $riskDistributionTotal) * 100) }}%"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="mt-4 rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-700/10 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">{{ __('No open risk alerts in the selected scope.') }}</p>
                    @endif
                </div>
            </div>
        </section>

        <section id="feed" class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-reviews-section="feed">
            <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                <div>
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Feed') }}</h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Use the Reviews table for Location, Rating, Answered, Risk, Date, Sentiment, and Reportability filters.') }}</p>
                </div>
                @if (($workspaceLinks[__('Feed')]['enabled'] ?? false) && ($workspaceLinks[__('Feed')]['url'] ?? null))
                    <a href="{{ $workspaceLinks[__('Feed')]['url'] }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">{{ __('Open Reviews') }}</a>
                @endif
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <th class="py-2 pr-3">{{ __('Date') }}</th>
                            <th class="py-2 pr-3">{{ __('Location') }}</th>
                            <th class="py-2 pr-3">{{ __('Reviewer') }}</th>
                            <th class="py-2 pr-3">{{ __('Rating') }}</th>
                            <th class="py-2 pr-3">{{ __('Review excerpt') }}</th>
                            <th class="py-2 pr-3">{{ __('Status') }}</th>
                            <th class="py-2 pr-3">{{ __('Risk') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($recentReviews as $review)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-3">{{ $review['reviewed_at'] ? \Illuminate\Support\Carbon::parse($review['reviewed_at'])->toDateString() : __('Unknown') }}</td>
                                <td class="py-2 pr-3">{{ $review['location'] }}</td>
                                <td class="py-2 pr-3">{{ $review['reviewer_name'] }}</td>
                                <td class="py-2 pr-3">{{ $review['rating'] }}/5</td>
                                <td class="py-2 pr-3">{{ $review['excerpt'] }}</td>
                                <td class="py-2 pr-3">{{ $review['is_answered'] ? __('Answered') : __('Unanswered') }}</td>
                                <td class="py-2 pr-3">{{ $review['is_risky'] ? __('Needs attention') : __('Normal') }}</td>
                            </tr>
                        @empty
                            <tr><td class="py-3 text-gray-500" colspan="7">{{ __('Reviews appear after Google review sync completes.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section id="needs-reply" class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-reviews-section="needs-reply">
            <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                <div>
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Needs Reply') }}</h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Newest unanswered reviews from synced Google review rows.') }}</p>
                </div>
                @if (($workspaceLinks[__('Needs Reply')]['enabled'] ?? false) && ($workspaceLinks[__('Needs Reply')]['url'] ?? null))
                    <a href="{{ $workspaceLinks[__('Needs Reply')]['url'] }}" class="inline-flex items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">{{ __('Open Reviews filters') }}</a>
                @endif
            </div>
            <div class="mt-4 overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <th class="py-2 pr-3">{{ __('Date') }}</th>
                            <th class="py-2 pr-3">{{ __('Location') }}</th>
                            <th class="py-2 pr-3">{{ __('Rating') }}</th>
                            <th class="py-2 pr-3">{{ __('Review excerpt') }}</th>
                            <th class="py-2 pr-3">{{ __('Draft status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($needsReplyRows as $review)
                            <tr class="border-b border-gray-100 dark:border-gray-800">
                                <td class="py-2 pr-3">{{ $review['reviewed_at'] ? \Illuminate\Support\Carbon::parse($review['reviewed_at'])->toDateString() : __('Unknown') }}</td>
                                <td class="py-2 pr-3">{{ $review['location'] }}</td>
                                <td class="py-2 pr-3">{{ $review['rating'] }}/5</td>
                                <td class="py-2 pr-3">{{ $review['excerpt'] }}</td>
                                <td class="py-2 pr-3">{{ $review['draft_status'] }}</td>
                            </tr>
                        @empty
                            <tr><td class="py-3 text-gray-500" colspan="5">{{ __('No unanswered reviews in the selected scope.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="grid gap-4 xl:grid-cols-3">
            @foreach ([
                'ai-drafts' => [__('AI Drafts'), __('Review and copy brand-aware reply drafts. AI replies require human review.'), $workspaceLinks[__('AI Drafts')] ?? null],
                'risk-alerts' => [__('Risk Alerts'), __('Review urgent reputation risks before they escalate.'), $workspaceLinks[__('Risk Alerts')] ?? null],
                'reportable' => [__('Reportable'), __('Assess reviews that may qualify for reporting.'), $workspaceLinks[__('Reportable')] ?? null],
            ] as $anchor => [$title, $copy, $link])
                <article id="{{ $anchor }}" class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900" data-reviews-section="{{ $anchor }}">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ $title }}</h3>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $copy }}</p>
                    @if (($link['enabled'] ?? false) && ($link['url'] ?? null))
                        <a href="{{ $link['url'] }}" class="mt-4 inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">{{ __('Open :label', ['label' => $title]) }}</a>
                    @else
                        <p class="mt-4 rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-600 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">{{ __('This area appears when your role has permission.') }}</p>
                    @endif
                </article>
            @endforeach
        </section>

        <section class="rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900 dark:border-blue-900/60 dark:bg-blue-950/40 dark:text-blue-100" data-reviews-data-source-legend>
            <h3 class="font-semibold">{{ __('Data-source notes') }}</h3>
            <div class="mt-2 grid gap-2 md:grid-cols-2">
                <p>{{ __('Business Profile snapshot = official Google rating and total reviews.') }}</p>
                <p>{{ __('Synced reviews = feed, new reviews, unanswered reviews, trends, risks, and recent activity.') }}</p>
                <p>{{ __('AI Drafts = reply drafts that require human review before use.') }}</p>
                <p>{{ __('Google only. Other review sources are not shown unless implemented.') }}</p>
            </div>
        </section>
    </div>
</x-filament-panels::page>
