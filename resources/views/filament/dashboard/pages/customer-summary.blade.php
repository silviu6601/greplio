<x-filament-panels::page>
    @php
        $data = $this->summaryState();
        $loop = $data['loop'] ?? [];
        $weekly = $data['weekly'] ?? null;
        $firstMonth = $data['first_month'] ?? null;
        $monthly = $data['monthly'] ?? null;
        $monthlyUrl = $data['monthly_url'] ?? null;
        $monthlyHistoryUrl = $data['monthly_history_url'] ?? null;
        $tenant = $data['tenant'] ?? null;
        $demo = $tenant?->is_demo === true;
        $weeklyFacts = $weekly?->facts ?? ($weekly?->metrics ?? []);
        $monthFacts = $firstMonth?->facts ?? ($firstMonth?->metrics ?? []);
        $monthsFacts = $monthly?->facts ?? ($monthly?->metrics ?? []);
    @endphp

    <div class="space-y-6">
        @if (($data['available'] ?? false) === false)
            <div class="rounded-lg border border-gray-950/10 bg-white px-6 py-10 text-center dark:border-white/10 dark:bg-white/5">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Your summary will appear after Go Live.') }}</h2>
                <p class="mx-auto mt-1 max-w-2xl text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Greplio keeps monitoring and preparing safe internal work automatically; summaries are generated on schedule without needing you to log in.') }}
                </p>
            </div>
        @else
            @if ($demo)
                <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-600/10 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                    <span class="mr-2 inline-flex rounded-full bg-amber-600 px-2 py-0.5 text-xs font-bold uppercase tracking-wide text-white dark:bg-amber-500 dark:text-gray-950">Sample data</span>
                    {{ __('This is a synthetic sample summary showing how Greplio reports a first month. No external actions or notifications are sent from demo data.') }}
                </div>
            @endif

            @if ($weekly !== null)
                <x-filament::section data-greplio-weekly-brief>
                    <div class="mb-4 flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('Weekly Greplio brief') }}</h2>
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ $weeklyFacts['period_start'] ?? '' }} — {{ $weeklyFacts['period_end'] ?? '' }}
                            </p>
                        </div>
                        <span class="inline-flex items-center rounded-full bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-700 ring-1 ring-teal-600/20 dark:bg-teal-500/10 dark:text-teal-300">{{ __('Generated automatically') }}</span>
                    </div>
                    <pre class="whitespace-pre-wrap font-sans text-sm text-gray-700 dark:text-gray-300">{{ $weekly->summary_text }}</pre>
                </x-filament::section>
            @endif

            @if ($monthly !== null)
                <x-filament::section data-greplio-monthly-review>
                    <div class="mb-4 flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('Monthly Greplio value review') }}</h2>
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ $monthsFacts['period_label'] ?? '' }} · {{ $monthsFacts['period_start'] ?? '' }} — {{ $monthsFacts['period_end'] ?? '' }}
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if ($monthlyUrl !== null)
                                <a href="{{ $monthlyUrl }}" class="inline-flex items-center gap-2 rounded-md bg-teal-700 px-3 py-2 text-sm font-medium text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400">
                                    {{ __('Open monthly review') }}
                                </a>
                            @endif
                            @if ($monthlyHistoryUrl !== null)
                                <a href="{{ $monthlyHistoryUrl }}" class="inline-flex items-center gap-2 rounded-md bg-gray-100 px-3 py-2 text-sm font-medium text-gray-800 hover:bg-gray-200 dark:bg-white/10 dark:text-gray-100">
                                    {{ __('All monthly reviews') }}
                                </a>
                            @endif
                        </div>
                    </div>
                    <pre class="whitespace-pre-wrap font-sans text-sm text-gray-700 dark:text-gray-300">{{ $monthly->summary_text }}</pre>
                    <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Greplio found') }}</p>
                            <ul class="mt-1 space-y-0.5 text-sm text-gray-800 dark:text-gray-200">
                                @forelse (($monthsFacts['executive_summary']['found'] ?? []) as $row)
                                    <li>{{ $row }}</li>
                                @empty
                                    <li class="text-gray-500 dark:text-gray-400">{{ __('Nothing material') }}</li>
                                @endforelse
                            </ul>
                        </div>
                        <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Greplio prepared') }}</p>
                            <ul class="mt-1 space-y-0.5 text-sm text-gray-800 dark:text-gray-200">
                                @forelse (($monthsFacts['executive_summary']['prepared'] ?? []) as $row)
                                    <li>{{ $row }}</li>
                                @empty
                                    <li class="text-gray-500 dark:text-gray-400">{{ __('Nothing new') }}</li>
                                @endforelse
                            </ul>
                        </div>
                        <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Your team completed') }}</p>
                            <ul class="mt-1 space-y-0.5 text-sm text-gray-800 dark:text-gray-200">
                                @forelse (($monthsFacts['executive_summary']['completed'] ?? []) as $row)
                                    <li>{{ $row }}</li>
                                @empty
                                    <li class="text-gray-500 dark:text-gray-400">{{ __('None recorded') }}</li>
                                @endforelse
                            </ul>
                        </div>
                        <div class="rounded-lg bg-gray-50 p-3 dark:bg-gray-950">
                            <p class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Still needs attention') }}</p>
                            <ul class="mt-1 space-y-0.5 text-sm text-gray-800 dark:text-gray-200">
                                @forelse (($monthsFacts['executive_summary']['needs_attention'] ?? []) as $row)
                                    <li>{{ $row }}</li>
                                @empty
                                    <li class="text-gray-500 dark:text-gray-400">{{ __('Nothing needs you right now') }}</li>
                                @endforelse
                            </ul>
                        </div>
                    </div>
                </x-filament::section>
            @endif

            @if ($firstMonth !== null)
                <x-filament::section data-greplio-first-month>
                    <div class="mb-4 flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('First month with Greplio') }}</h2>
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ $monthFacts['period_start'] ?? '' }} — {{ $monthFacts['period_end'] ?? '' }}
                            </p>
                        </div>
                    </div>
                    <pre class="whitespace-pre-wrap font-sans text-sm text-gray-700 dark:text-gray-300">{{ $firstMonth->summary_text }}</pre>

                    <div class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        @php
                            $changes = $monthFacts['changes'] ?? [];
                            $prepared = $monthFacts['prepared'] ?? [];
                            $outcomes = $monthFacts['outcomes'] ?? [];
                        @endphp
                        <div>
                            <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('What changed') }}</h3>
                            <ul class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                                <li>{{ __(':count new reviews', ['count' => $changes['new_reviews'] ?? 0]) }}</li>
                                <li>{{ __(':count important', ['count' => $changes['important_new_reviews'] ?? 0]) }}</li>
                                <li>{{ __(':count unanswered', ['count' => $changes['unanswered_new_reviews'] ?? 0]) }}</li>
                            </ul>
                        </div>
                        <div>
                            <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('What Greplio did') }}</h3>
                            <ul class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                                <li>{{ __(':count reply drafts', ['count' => $prepared['reply_drafts'] ?? 0]) }}</li>
                                <li>{{ __(':count Google Post drafts', ['count' => $prepared['google_post_drafts'] ?? 0]) }}</li>
                                <li>{{ __(':count issues found · :resolved resolved', ['count' => $prepared['issues_found'] ?? 0, 'resolved' => $prepared['issues_resolved'] ?? 0]) }}</li>
                                <li>{{ __(':count actions created · :done completed', ['count' => $prepared['tasks_created'] ?? 0, 'done' => $prepared['tasks_completed'] ?? 0]) }}</li>
                            </ul>
                        </div>
                        <div>
                            <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Results observed') }}</h3>
                            <ul class="mt-2 space-y-1 text-sm text-gray-700 dark:text-gray-300">
                                <li>{{ __(':count resolved and stable', ['count' => $outcomes['resolved_stable'] ?? 0]) }}</li>
                                <li>{{ __(':count improving after action', ['count' => $outcomes['improving'] ?? 0]) }}</li>
                                <li class="text-xs text-gray-500 dark:text-gray-400">{{ __('Observed after action — causality not claimed.') }}</li>
                            </ul>
                        </div>
                        <div>
                            <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">{{ __('Needs you') }}</h3>
                            <p class="mt-2 text-sm font-medium text-gray-900 dark:text-white">
                                {{ $monthFacts['needs_you']['priority_title'] ?? ($loop['what_happens_next']['title'] ?? 'Nothing needs you right now') }}
                            </p>
                        </div>
                    </div>
                </x-filament::section>
            @endif

            @if ($weekly === null && $firstMonth === null)
                <div class="rounded-lg border border-gray-950/10 bg-white px-6 py-10 text-center dark:border-white/10 dark:bg-white/5">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Your first summary is being prepared.') }}</h2>
                    <p class="mx-auto mt-1 max-w-2xl text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Greplio generates a weekly brief automatically from monitored activity — you do not need to log in for it to be created.') }}
                    </p>
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
