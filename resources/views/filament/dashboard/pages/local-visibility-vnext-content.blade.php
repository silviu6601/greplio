@php
    $portfolio = $this->portfolio();
    $rows = $portfolio['rows'];
    $summary = $portfolio['summary'];
    $selected = $this->selectedRow();
    $colorMap = [
        'STRONG' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300',
        'MIXED' => 'bg-amber-50 text-amber-700 dark:bg-amber-950 dark:text-amber-300',
        'WEAK' => 'bg-red-50 text-red-700 dark:bg-red-950 dark:text-red-300',
        'NOT_ENOUGH_DATA' => 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-300',
        'NOT_MEASURED' => 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-300',
    ];
@endphp

<div class="space-y-4">
        <p class="text-sm text-gray-600 dark:text-gray-300">
            {{ trans_choice('{1} :count location monitored|[2,*] :count locations monitored', $summary['locations_total'], ['count' => $summary['locations_total']]) }}
            ·
            {{ trans_choice('{1} :count has both visibility views|[2,*] :count have both visibility views', $summary['full_visibility_ready'], ['count' => $summary['full_visibility_ready']]) }}
            ·
            {{ trans_choice('{1} :count still gathering broader-area data|[2,*] :count still gathering broader-area data', $summary['gathering_data'], ['count' => $summary['gathering_data']]) }}
        </p>
        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ trans_choice('{1} :count near view ready|[2,*] :count near views ready', $summary['near_view_ready'], ['count' => $summary['near_view_ready']]) }}
            · {{ trans_choice('{1} :count area view ready|[2,*] :count area views ready', $summary['area_view_ready'], ['count' => $summary['area_view_ready']]) }}
            · {{ trans_choice('{1} :count with trend history|[2,*] :count with trend history', $summary['trend_ready'], ['count' => $summary['trend_ready']]) }}
        </p>

        @if ($summary['location_review_needed'] > 0)
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200">
                {{ trans_choice(
                    '{1} :count location needs its location information reviewed before Greplio measures it|[2,*] :count locations need their location information reviewed before Greplio measures them',
                    $summary['location_review_needed'],
                    ['count' => $summary['location_review_needed']],
                ) }}
            </div>
        @endif

        @if ($summary['needing_refresh'] > 0)
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-800 dark:bg-amber-950">
                <p class="text-sm text-amber-900 dark:text-amber-200">
                    {{ trans_choice(
                        '{1} :count location needs a measurement refresh.|[2,*] :count locations need a measurement refresh.',
                        $summary['needing_refresh'],
                        ['count' => $summary['needing_refresh']],
                    ) }}
                    {{ __('Greplio measures every location automatically every :days days.', ['days' => $portfolio['cadence_days']]) }}
                </p>
            </div>
        @endif

        {{-- Desktop / tablet portfolio table --}}
        <div class="hidden overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900 sm:block">
            <table class="w-full text-left text-sm">
                <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:bg-white/5 dark:text-gray-400">
                    <tr>
                        <th class="px-4 py-3">{{ __('Location') }}</th>
                        <th class="px-4 py-3">{{ __('Near your business') }}</th>
                        <th class="px-4 py-3">{{ __('Across your area') }}</th>
                        <th class="px-4 py-3">{{ __('Trend') }}</th>
                        <th class="px-4 py-3">{{ __('Biggest opportunity') }}</th>
                        <th class="px-4 py-3">{{ __('Next step') }}</th>
                        <th class="px-4 py-3">{{ __('Last checked') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($rows as $row)
                        <tr
                            wire:key="visibility-row-{{ $row['location_id'] }}"
                            wire:click="selectLocation({{ $row['location_id'] }})"
                            class="cursor-pointer align-top hover:bg-gray-50 dark:hover:bg-white/5"
                        >
                            <td class="px-4 py-3 font-semibold text-gray-950 dark:text-white">
                                {{ $row['location'] }}
                                @if ($row['city'] !== '')
                                    <span class="block text-xs font-normal text-gray-400">{{ $row['city'] }}</span>
                                @endif
                                @if ($row['location_truth_message'] !== null)
                                    <span class="mt-1 block text-xs font-normal text-amber-700 dark:text-amber-300">
                                        {{ $row['location_truth_message'] }}
                                    </span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $colorMap[$row['near_state']] ?? '' }}">
                                    {{ $row['near_label'] }}
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-medium {{ $colorMap[$row['area_state']] ?? '' }}">
                                    {{ $row['area_label'] }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $row['trend_label'] }}</td>
                            <td class="px-4 py-3 text-gray-700 dark:text-gray-300">
                                {{ $row['biggest_opportunity'] ?? $row['opportunity_unavailable'] }}
                            </td>
                            <td class="px-4 py-3">
                                @if ($row['next_step']['url'] !== null)
                                    <a
                                        href="{{ $row['next_step']['url'] }}"
                                        wire:click.stop
                                        class="text-primary-600 hover:underline dark:text-primary-400"
                                    >{{ $row['next_step']['title'] }}</a>
                                @else
                                    <span class="text-gray-700 dark:text-gray-300">{{ $row['next_step']['title'] }}</span>
                                @endif
                                @if ($row['next_step']['note'] !== null)
                                    <span class="block text-xs text-gray-400">{{ $row['next_step']['note'] }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-gray-500 dark:text-gray-400">{{ $row['last_checked_label'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{-- Mobile cards --}}
        <div class="space-y-3 sm:hidden">
            @foreach ($rows as $row)
                <button
                    type="button"
                    wire:key="visibility-card-{{ $row['location_id'] }}"
                    wire:click="selectLocation({{ $row['location_id'] }})"
                    class="w-full rounded-xl border border-gray-200 bg-white p-4 text-left dark:border-white/10 dark:bg-gray-900"
                >
                    <span class="block font-semibold text-gray-950 dark:text-white">{{ $row['location'] }}</span>
                    <span class="mt-2 flex flex-wrap gap-2 text-xs">
                        <span class="rounded-full px-2 py-0.5 {{ $colorMap[$row['near_state']] ?? '' }}">{{ __('Near') }}: {{ $row['near_label'] }}</span>
                        <span class="rounded-full px-2 py-0.5 {{ $colorMap[$row['area_state']] ?? '' }}">{{ __('Across area') }}: {{ $row['area_label'] }}</span>
                        <span class="rounded-full bg-gray-100 px-2 py-0.5 text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ $row['trend_label'] }}</span>
                    </span>
                    <span class="mt-2 block text-sm text-gray-600 dark:text-gray-300">
                        {{ $row['biggest_opportunity'] ?? $row['opportunity_unavailable'] }}
                    </span>
                    <span class="mt-1 block text-sm font-medium text-primary-600 dark:text-primary-400">
                        {{ $row['next_step']['title'] }}
                    </span>
                    @if ($row['location_truth_message'] !== null)
                        <span class="mt-1 block text-xs text-amber-700 dark:text-amber-300">{{ $row['location_truth_message'] }}</span>
                    @endif
                    <span class="mt-1 block text-xs text-gray-400">{{ __('Last checked') }}: {{ $row['last_checked_label'] }}</span>
                </button>
            @endforeach
        </div>
    </div>

    {{-- Right slide-over: one location in plain language --}}
    @if ($selected !== null)
        <div
            wire:key="visibility-drawer-{{ $selected['location_id'] }}"
            class="fixed inset-0 z-40 flex justify-end"
            data-visibility-drawer
        >
            <div class="absolute inset-0 bg-gray-950/40" wire:click="closeLocation"></div>

            <aside class="relative flex h-full w-full max-w-2xl flex-col overflow-y-auto bg-white p-6 shadow-xl dark:bg-gray-900">
                <div class="flex items-start justify-between gap-4">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $selected['location'] }}</h2>
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Last checked') }}: {{ $selected['last_checked_label'] }}
                            · {{ __('Measured every :days days', ['days' => $portfolio['cadence_days']]) }}
                        </p>
                    </div>
                    <button type="button" wire:click="closeLocation" class="text-gray-400 hover:text-gray-600">✕</button>
                </div>

                <section class="mt-5 rounded-lg border border-gray-200 p-4 dark:border-white/10">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Visibility summary') }}</h3>
                    <dl class="mt-2 grid grid-cols-1 gap-2 text-sm sm:grid-cols-3">
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Near your business') }}</dt>
                            <dd class="font-medium text-gray-950 dark:text-white">{{ $selected['near_label'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Across your area') }}</dt>
                            <dd class="font-medium text-gray-950 dark:text-white">{{ $selected['area_label'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">{{ __('Trend') }}</dt>
                            <dd class="font-medium text-gray-950 dark:text-white">{{ $selected['trend_label'] }}</dd>
                        </div>
                    </dl>
                    @if ($selected['location_truth_message'] !== null)
                        <p class="mt-3 rounded bg-amber-50 px-2 py-1 text-xs text-amber-800 dark:bg-amber-950 dark:text-amber-200">
                            {{ $selected['location_truth_message'] }} — {{ __('Greplio pauses measurements here until the market is confirmed.') }}
                        </p>
                    @endif
                    @if ($selected['measurement_failure_notice'] !== null)
                        <p class="mt-3 rounded bg-amber-50 px-2 py-1 text-xs text-amber-800 dark:bg-amber-950 dark:text-amber-200">
                            {{ $selected['measurement_failure_notice'] }}
                        </p>
                    @endif
                </section>

                <section class="mt-4">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('What Greplio found') }}</h3>
                    @if ($selected['what_i_found'] === [])
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                            {{ $selected['data_state'] === 'INSUFFICIENT_DATA' || $selected['data_state'] === 'NOT_MEASURED'
                                ? __('Not enough data yet — Greplio keeps measuring this location each week.')
                                : __('No measured pattern to describe yet.') }}
                        </p>
                    @else
                        <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-300">
                            @foreach ($selected['what_i_found'] as $fact)
                                <li>{{ $fact }}</li>
                            @endforeach
                        </ul>
                        @if ($selected['what_it_means'] !== null)
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ $selected['what_it_means'] }}</p>
                        @endif
                    @endif
                </section>

                <section class="mt-4">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Biggest opportunity') }}</h3>
                    <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">
                        {{ $selected['biggest_opportunity'] ?? $selected['opportunity_unavailable'] }}
                    </p>
                </section>

                <section class="mt-4 rounded-lg bg-gray-50 p-4 dark:bg-white/5">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('What to do next') }}</h3>
                    <p class="mt-2 font-medium text-gray-950 dark:text-white">{{ $selected['next_step']['title'] }}</p>
                    @if ($selected['next_step']['why'] !== '')
                        <p class="text-sm text-gray-600 dark:text-gray-300">{{ $selected['next_step']['why'] }}</p>
                    @endif
                    @if ($selected['next_step']['note'] !== null)
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $selected['next_step']['note'] }}</p>
                    @endif
                    @if ($selected['next_step']['url'] !== null)
                        <a
                            href="{{ $selected['next_step']['url'] }}"
                            class="mt-3 inline-flex rounded-lg bg-primary-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-primary-500"
                        >{{ __('Open') }} {{ $selected['next_step']['title'] }}</a>
                    @endif
                </section>

                <section class="mt-4">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Searches to watch') }}</h3>
                    <div class="mt-2 space-y-2">
                        @foreach ($selected['searches'] as $search)
                            <div class="rounded border border-gray-200 px-3 py-2 text-sm dark:border-white/10">
                                <p class="font-medium text-gray-950 dark:text-white">{{ $search['term'] }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    {{ __('Near your business') }}: {{ $search['near']['label'] }}
                                    · {{ __('Across your area') }}: {{ $search['area']['label'] }}
                                    · {{ __('Trend') }}: {{ $search['trend'] }}
                                </p>
                            </div>
                        @endforeach
                    </div>
                </section>

                <section class="mt-4">
                    <h3 class="text-xs font-bold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Competitors to watch') }}</h3>
                    <p class="text-xs text-gray-400">
                        {{ __('Businesses that repeatedly appeared in recent sampled searches (last :days days).', ['days' => $selected['competitor_window_days']]) }}
                    </p>
                    @if ($selected['competitors'] === [])
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __('No recurring competitor in the recent sample.') }}</p>
                    @else
                        <ul class="mt-2 space-y-2 text-sm">
                            @foreach ($selected['competitors'] as $competitor)
                                <li class="rounded border border-gray-200 px-3 py-2 dark:border-white/10">
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $competitor['name'] }}</span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400">
                                        {{ __('Appeared in :count sampled searches', ['count' => $competitor['occurrences']]) }}
                                        @if ($competitor['rating'] !== null)
                                            · ⭐ {{ number_format((float) $competitor['rating'], 1) }}
                                        @endif
                                        @if ($competitor['review_count'] !== null)
                                            · {{ trans_choice('{1} :count review|[2,*] :count reviews', $competitor['review_count'], ['count' => $competitor['review_count']]) }}
                                        @endif
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                <details class="mt-5 rounded-lg border border-gray-200 p-4 dark:border-white/10">
                    <summary class="cursor-pointer text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Measurement details') }}</summary>
                    <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                        {{ __('Greplio samples a small set of tracked searches from two geographic views: near your business and across your area. Positions are observations from those samples, not a permanent Google rank.') }}
                    </p>
                    <ul class="mt-2 space-y-1 text-xs text-gray-600 dark:text-gray-400">
                        <li>{{ __('Observations stored') }}: {{ $selected['observations'] }}</li>
                        <li>{{ __('Tracked searches') }}: {{ count($selected['searches']) }}</li>
                        @if ($selected['strongest_search'] !== null)
                            <li>{{ __('Strongest measured search') }}: {{ $selected['strongest_search'] }}</li>
                        @endif
                        @if ($selected['weakest_search'] !== null)
                            <li>{{ __('Weakest measured search') }}: {{ $selected['weakest_search'] }}</li>
                        @endif
                        <li>{{ __('Last intelligence update') }}: {{ $selected['last_intelligence_at'] ?? __('Not analysed yet') }}</li>
                    </ul>
                </details>
            </aside>
        </div>
    @endif
