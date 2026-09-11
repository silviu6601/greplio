<x-filament-panels::page>
    @php
        $facts = $this->facts();
        $links = $this->linkMap();
        $tenant = $this->tenant();
        $demo = (bool) ($facts['sample_data'] ?? false);
        $executive = $facts['executive_summary'] ?? [];
        $monitoring = $facts['monitoring'] ?? [];
        $reputation = $facts['reputation'] ?? [];
        $ownerMetrics = $reputation['owner_metrics'] ?? [];
        $profile = $facts['profile_health'] ?? [];
        $posts = $facts['google_posts'] ?? [];
        $visibility = $facts['local_visibility'] ?? null;
        $issues = $facts['issues_tasks'] ?? [];
        $outcomes = $facts['outcomes'] ?? null;
        $needsYou = $facts['needs_you'] ?? [];
        $operational = $facts['operational_health'] ?? [];
        $next = $facts['next_month'] ?? [];
        $periodLabel = $facts['period_label'] ?? ($this->review()->period_start?->format('F Y') ?? __('Monthly review'));
    @endphp

    <div class="space-y-6" data-greplio-monthly-value-review>
        @if ($demo)
            <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-600/10 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                <span class="mr-2 inline-flex rounded-full bg-amber-600 px-2 py-0.5 text-xs font-bold uppercase tracking-wide text-white dark:bg-amber-500 dark:text-gray-950">{{ __('Sample data') }}</span>
                {{ __('This is a synthetic sample monthly review showing what Greplio would report for a real month. No external actions or notifications are sent from demo data.') }}
            </div>
        @endif

        <x-filament::section data-greplio-monthly-executive-summary>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="text-xl font-semibold text-gray-950 dark:text-white">{{ __('Monthly Greplio value review') }}</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        {{ $periodLabel }} · {{ $facts['period_start'] ?? '' }} – {{ $facts['period_end'] ?? '' }}
                    </p>
                </div>
                <span class="inline-flex items-center rounded-full bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-700 ring-1 ring-teal-600/20 dark:bg-teal-500/10 dark:text-teal-300">
                    {{ __('Generated automatically') }}
                </span>
            </div>

            <div class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-gray-950">
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('This month Greplio found') }}</p>
                    <ul class="mt-2 space-y-1 text-sm text-gray-800 dark:text-gray-200">
                        @forelse (($executive['found'] ?? []) as $row)
                            <li>{{ $row }}</li>
                        @empty
                            <li class="text-gray-500 dark:text-gray-400">{{ __('Nothing material to report') }}</li>
                        @endforelse
                    </ul>
                </div>
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-gray-950">
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Greplio prepared') }}</p>
                    <ul class="mt-2 space-y-1 text-sm text-gray-800 dark:text-gray-200">
                        @forelse (($executive['prepared'] ?? []) as $row)
                            <li>{{ $row }}</li>
                        @empty
                            <li class="text-gray-500 dark:text-gray-400">{{ __('Nothing new needed preparation') }}</li>
                        @endforelse
                    </ul>
                </div>
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-gray-950">
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Your team completed') }}</p>
                    <ul class="mt-2 space-y-1 text-sm text-gray-800 dark:text-gray-200">
                        @forelse (($executive['completed'] ?? []) as $row)
                            <li>{{ $row }}</li>
                        @empty
                            <li class="text-gray-500 dark:text-gray-400">{{ __('No completed work recorded this month') }}</li>
                        @endforelse
                    </ul>
                </div>
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-gray-950">
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Results observed') }}</p>
                    <ul class="mt-2 space-y-1 text-sm text-gray-800 dark:text-gray-200">
                        @forelse (($executive['outcomes'] ?? []) as $row)
                            <li>{{ $row }}</li>
                        @empty
                            <li class="text-gray-500 dark:text-gray-400">{{ __('No measurable change recorded yet') }}</li>
                        @endforelse
                    </ul>
                </div>
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-gray-950">
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Still needs attention') }}</p>
                    <ul class="mt-2 space-y-1 text-sm text-gray-800 dark:text-gray-200">
                        @forelse (($executive['needs_attention'] ?? []) as $row)
                            <li>{{ $row }}</li>
                        @empty
                            <li class="text-gray-500 dark:text-gray-400">{{ __('Nothing needs you right now') }}</li>
                        @endforelse
                    </ul>
                </div>
                <div class="rounded-lg bg-gray-50 p-4 dark:bg-gray-950">
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Next priority') }}</p>
                    @if (filled($next['priority_title'] ?? null))
                        <p class="mt-2 text-sm font-medium text-gray-900 dark:text-white">
                            @if (filled($links[$next['priority_link'] ?? ''] ?? null))
                                <a href="{{ $links[$next['priority_link']] }}" class="underline decoration-teal-600/40 hover:decoration-teal-600">{{ $next['priority_title'] }}</a>
                            @else
                                {{ $next['priority_title'] }}
                            @endif
                        </p>
                    @else
                        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Greplio keeps monitoring — nothing needs you right now') }}</p>
                    @endif
                </div>
            </div>
        </x-filament::section>

        <x-filament::section data-greplio-monthly-monitoring>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('What Greplio watched') }}</h3>
            <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $facts['summary_text'] ? str((string) $facts['summary_text'])->before("\n")->toString() : '' }}</p>

            <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Locations monitored') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $monitoring['locations_monitored'] ?? 0 }} / {{ $monitoring['locations_expected'] ?? 0 }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Days with confirmed monitoring') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $monitoring['covered_days'] ?? 0 }} / {{ $monitoring['period_days'] ?? 0 }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Last confirmed sync') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $monitoring['last_successful_sync_at'] ?? __('No confirmed sync recorded') }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Monitoring interruptions') }}</p>
                    @if (($monitoring['interrupted'] ?? false) === true)
                        <p class="mt-1 text-sm font-medium text-orange-700 dark:text-orange-400">
                            {{ trans_choice(':count day|:count days', (int) ($monitoring['interruption_days'] ?? 0), ['count' => (int) ($monitoring['interruption_days'] ?? 0)]) }}
                        </p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('Monitoring was not continuous this month. Greplio only reports what it could actually observe.') }}
                        </p>
                    @else
                        <p class="mt-1 text-sm font-medium text-emerald-700 dark:text-emerald-400">{{ __('Continuous monitoring') }}</p>
                    @endif
                </div>
            </div>
        </x-filament::section>

        <x-filament::section data-greplio-monthly-reputation>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Reputation') }}</h3>
            <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Google rating') }}</p>
                    @if (($ownerMetrics['available'] ?? false) === true)
                        <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">
                            {{ $ownerMetrics['rating_start'] ?? '—' }} → {{ $ownerMetrics['rating_end'] ?? '—' }}
                        </p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Start of month → end of month (Google owner data)') }}</p>
                    @else
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Google profile metrics unavailable this month') }}</p>
                    @endif
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Total reviews') }}</p>
                    @if (($ownerMetrics['available'] ?? false) === true)
                        <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">
                            {{ $ownerMetrics['review_count_start'] ?? '—' }} → {{ $ownerMetrics['review_count_end'] ?? '—' }}
                        </p>
                    @else
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">—</p>
                    @endif
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('New reviews this month') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $reputation['new_reviews'] ?? 0 }}</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __(':count important', ['count' => $reputation['important_reviews'] ?? 0]) }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Review replies') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">
                        {{ __(':prepared prepared · :approved approved', ['prepared' => $reputation['replies_prepared'] ?? 0, 'approved' => $reputation['replies_approved'] ?? 0]) }}
                    </p>
                    @if (($reputation['awaiting_reply'] ?? 0) > 0)
                        <p class="text-xs text-orange-700 dark:text-orange-400">{{ __(':count still waiting for a reply', ['count' => $reputation['awaiting_reply']]) }}</p>
                    @endif
                    @if (filled($links['reviews'] ?? null))
                        <a href="{{ $links['reviews'] }}" class="mt-1 inline-block text-xs font-medium text-teal-700 underline dark:text-teal-400">{{ __('Open reviews') }}</a>
                    @endif
                </div>
            </div>
        </x-filament::section>

        <x-filament::section data-greplio-monthly-profile-health>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google profile health') }}</h3>
            <div class="mt-4 grid gap-4 sm:grid-cols-3">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Issues found') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $profile['issues_found'] ?? 0 }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Issues resolved') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $profile['issues_resolved'] ?? 0 }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Still open') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $profile['issues_open'] ?? 0 }}</p>
                    @if (filled($profile['current_issue'] ?? null))
                        <p class="text-xs text-orange-700 dark:text-orange-400">{{ $profile['current_issue'] }}</p>
                    @endif
                    @if (filled($links['profile_health'] ?? null))
                        <a href="{{ $links['profile_health'] }}" class="mt-1 inline-block text-xs font-medium text-teal-700 underline dark:text-teal-400">{{ __('Open profile health') }}</a>
                    @endif
                </div>
            </div>
        </x-filament::section>

        <x-filament::section data-greplio-monthly-google-posts>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google Posts') }}</h3>
            <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                @foreach ([
                    'prepared' => __('Prepared'),
                    'approved' => __('Approved'),
                    'published' => __('Published'),
                    'failed' => __('Failed'),
                    'cancelled' => __('Cancelled / rejected'),
                ] as $key => $label)
                    <div>
                        <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $label }}</p>
                        <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $posts[$key] ?? 0 }}</p>
                    </div>
                @endforeach
            </div>
            @if (filled($links['google_posts'] ?? null))
                <a href="{{ $links['google_posts'] }}" class="mt-3 inline-block text-xs font-medium text-teal-700 underline dark:text-teal-400">{{ __('Open Google Posts') }}</a>
            @endif
        </x-filament::section>

        @if ($visibility !== null)
            <x-filament::section data-greplio-monthly-local-visibility>
                <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Local visibility') }}</h3>
                <div class="mt-4 grid gap-4 sm:grid-cols-3">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Observations') }}</p>
                        <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $visibility['observations'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Locations covered') }}</p>
                        <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $visibility['locations_covered'] ?? 0 }}</p>
                    </div>
                    <div>
                        <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Gaps observed') }}</p>
                        <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $visibility['gaps_observed'] ?? 0 }}</p>
                        @if (filled($links['local_visibility'] ?? null))
                            <a href="{{ $links['local_visibility'] }}" class="mt-1 inline-block text-xs font-medium text-teal-700 underline dark:text-teal-400">{{ __('Open local visibility') }}</a>
                        @endif
                    </div>
                </div>
            </x-filament::section>
        @endif

        <x-filament::section data-greplio-monthly-issues>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Issues and actions') }}</h3>
            <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Issues found') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $issues['issues_found'] ?? 0 }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Issues resolved') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $issues['issues_resolved'] ?? 0 }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Actions completed') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $issues['tasks_completed'] ?? 0 }}</p>
                </div>
                <div>
                    <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Issues still open') }}</p>
                    <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $issues['issues_open'] ?? 0 }}</p>
                    @if (filled($links['growth_and_issues'] ?? null))
                        <a href="{{ $links['growth_and_issues'] }}" class="mt-1 inline-block text-xs font-medium text-teal-700 underline dark:text-teal-400">{{ __('Open growth & issues') }}</a>
                    @endif
                </div>
            </div>
        </x-filament::section>

        @if ($outcomes !== null)
            <x-filament::section data-greplio-monthly-outcomes>
                <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Results observed') }}</h3>
                <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ([
                        'resolved_stable' => __('Resolved and stable'),
                        'improving' => __('Improving'),
                        'no_measurable_change' => __('No measurable change'),
                        'follow_up_due' => __('Follow-up due'),
                    ] as $key => $label)
                        <div>
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $label }}</p>
                            <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ $outcomes[$key] ?? 0 }}</p>
                        </div>
                    @endforeach
                </div>
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Observed after action — Greplio does not claim that an action caused the change.') }}
                </p>
            </x-filament::section>
        @endif

        <x-filament::section data-greplio-monthly-needs-you>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Needs you') }}</h3>
            @if (filled($needsYou['priority_title'] ?? null))
                <p class="mt-2 text-sm font-medium text-gray-900 dark:text-white">
                    @if (filled($links[$needsYou['priority_link'] ?? ''] ?? null))
                        <a href="{{ $links[$needsYou['priority_link']] }}" class="underline decoration-teal-600/40 hover:decoration-teal-600">{{ $needsYou['priority_title'] }}</a>
                    @else
                        {{ $needsYou['priority_title'] }}
                    @endif
                </p>
                @if (filled($needsYou['priority_summary'] ?? null))
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $needsYou['priority_summary'] }}</p>
                @endif
            @else
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing needs you right now') }}</p>
            @endif

            @if (count($needsYou['secondary'] ?? []) > 0)
                <ul class="mt-3 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    @foreach ($needsYou['secondary'] as $row)
                        <li>· {{ $row['title'] ?? '' }} @if (filled($row['detail'] ?? null))<span class="text-gray-500 dark:text-gray-400">({{ $row['detail'] }})</span>@endif</li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>

        <x-filament::section data-greplio-monthly-operational-health>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Greplio operational health') }}</h3>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Separate from your business results — this is about Greplio monitoring itself.') }}</p>
            <ul class="mt-3 space-y-2 text-sm">
                @forelse (($operational['items'] ?? []) as $item)
                    <li class="flex flex-wrap items-start gap-2">
                        <span @class([
                            'inline-flex rounded-full px-2 py-0.5 text-xs font-semibold',
                            'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300' => ($item['state'] ?? '') === 'ok',
                            'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300' => ($item['state'] ?? '') === 'attention',
                            'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-300' => ($item['state'] ?? '') === 'critical',
                        ])>{{ str((string) ($item['label'] ?? ''))->headline() }}</span>
                        <span class="text-gray-700 dark:text-gray-300">{{ $item['detail'] ?? '' }}</span>
                        @if (filled($item['action'] ?? null))
                            <a href="{{ $links['profile_health'] ?? '#' }}" class="text-xs font-medium text-teal-700 underline dark:text-teal-400">{{ __('Reconnect Google') }}</a>
                        @endif
                    </li>
                @empty
                    <li class="text-gray-500 dark:text-gray-400">{{ __('No operational issues recorded.') }}</li>
                @endforelse
            </ul>
        </x-filament::section>

        <x-filament::section data-greplio-monthly-next-month>
            <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Next month') }}</h3>
            @if (filled($next['priority_title'] ?? null))
                <p class="mt-2 text-sm font-medium text-gray-900 dark:text-white">
                    @if (filled($links[$next['priority_link'] ?? ''] ?? null))
                        <a href="{{ $links[$next['priority_link']] }}" class="underline decoration-teal-600/40 hover:decoration-teal-600">{{ $next['priority_title'] }}</a>
                    @else
                        {{ $next['priority_title'] }}
                    @endif
                </p>
                @if (filled($next['priority_summary'] ?? null))
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $next['priority_summary'] }}</p>
                @endif
            @else
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Greplio keeps monitoring and will surface the next priority automatically.') }}</p>
            @endif

            @if (count($next['supporting'] ?? []) > 0)
                <ul class="mt-3 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    @foreach ($next['supporting'] as $row)
                        <li>
                            ·
                            @if (filled($links[$row['link'] ?? ''] ?? null))
                                <a href="{{ $links[$row['link']] }}" class="underline decoration-teal-600/40 hover:decoration-teal-600">{{ $row['title'] ?? '' }}</a>
                            @else
                                {{ $row['title'] ?? '' }}
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>

        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('Greplio reports what it observed, prepared and completed. It never claims revenue, ranking or rating improvements caused by its work.') }}
        </p>
    </div>

    @if (request()->boolean('print'))
        <script>
            window.addEventListener('load', () => window.print());
        </script>
    @endif
</x-filament-panels::page>
