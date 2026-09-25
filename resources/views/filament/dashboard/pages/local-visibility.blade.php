<x-filament-panels::page>
    @if (\App\Filament\Dashboard\Pages\LocalVisibility::vnextEnabled())
        @include('filament.dashboard.pages.local-visibility-vnext-content')
    @else
    @php $summary = $this->summary(); @endphp
    <div class="space-y-6">
        <div class="rounded-lg border border-gray-950/10 bg-white px-4 py-3 text-sm text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
            {{ __('Local Google results vary based on where someone searches from. Greplio samples results near your business and from a broader market reference so one favorable search point doesn\'t tell the whole story. Positions are observed at a specific time and are never your exact Google ranking.') }}
        </div>

        @include('filament.dashboard.pages.local-visibility-manager', ['manager' => $summary['manager'] ?? []])

        @if (! $summary['measured'])
            <div class="rounded-lg border border-gray-950/10 bg-white px-6 py-10 text-center dark:border-white/10 dark:bg-white/5">
                <x-heroicon-o-magnifying-glass class="mx-auto h-10 w-10 text-gray-400 dark:text-gray-500" />
                <h2 class="mt-3 text-base font-semibold text-gray-950 dark:text-white">{{ __('Local visibility hasn\'t been measured yet.') }}</h2>
                <p class="mx-auto mt-1 max-w-2xl text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Greplio will track selected local searches for your locations once visibility scanning is enabled and run. No positions are estimated — only real observations are shown.') }}
                </p>
                <p class="mx-auto mt-2 max-w-2xl text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Start monitoring this location to measure how it appears in Google Maps.') }}
                </p>
                <p class="mt-4">
                    <a
                        href="{{ \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl('index', [], true, 'dashboard', tenant: filament()->getTenant()) }}"
                        class="inline-flex items-center gap-2 rounded-md bg-teal-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400"
                        data-local-visibility-empty-action
                    >
                        {{ __('Open locations') }}
                    </a>
                </p>
                @if (collect($summary['tracked_terms_by_location'])->flatten()->isNotEmpty())
                    <div class="mt-6">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Tracked searches ready to measure') }}</h3>
                        <div class="mx-auto mt-3 grid max-w-3xl gap-2 text-left sm:grid-cols-2">
                            @foreach ($summary['tracked_terms_by_location'] as $locationId => $terms)
                                @foreach ($terms as $term)
                                    <div class="rounded-lg border border-gray-950/10 px-3 py-2 text-sm text-gray-700 dark:border-white/10 dark:text-gray-300">
                                        <span class="font-medium">{{ $term }}</span>
                                    </div>
                                @endforeach
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        @else
            <div class="grid gap-4 sm:grid-cols-3">
                <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Tracked searches') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $summary['tracked_searches'] }}</p>
                </div>
                <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Near your location') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $summary['near_premises_found'] }}/{{ $summary['near_premises_tracked'] }}</p>
                    @if ($summary['near_premises_avg_position'] !== null)
                        <p class="mt-0.5 text-xs text-gray-400">{{ __('Avg observed position') }} #{{ $summary['near_premises_avg_position'] }}</p>
                    @endif
                </div>
                <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Market reference') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $summary['market_reference_found'] }}/{{ $summary['market_reference_tracked'] }}</p>
                    @if ($summary['market_reference_avg_position'] !== null)
                        <p class="mt-0.5 text-xs text-gray-400">{{ __('Avg observed position') }} #{{ $summary['market_reference_avg_position'] }}</p>
                    @endif
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Tracked searches') }}</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-gray-950/10 bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">{{ __('Location') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Search') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Near your location') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Market reference') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Gap') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Trend') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Last checked') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-950/5 dark:divide-white/5">
                            @foreach ($summary['rows'] as $row)
                                <tr>
                                    <td class="px-4 py-3 font-medium text-gray-950 dark:text-white">{{ $row['location_name'] }}</td>
                                    <td class="px-4 py-3">
                                        <span class="font-medium text-gray-800 dark:text-gray-200">{{ $row['search'] }}</span>
                                        @if ($row['intent_class'])
                                            <p class="mt-0.5 text-xs text-gray-400">{{ $row['intent_class'] }}</p>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        @include('filament.dashboard.pages.local-visibility-origin-cell', ['cell' => $row, 'prefix' => 'near'])
                                    </td>
                                    <td class="px-4 py-3">
                                        @include('filament.dashboard.pages.local-visibility-origin-cell', ['cell' => $row, 'prefix' => 'market'])
                                    </td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">
                                        @if ($row['position_gap'] !== null)
                                            <span class="font-medium text-gray-950 dark:text-white">
                                                {{ $row['position_gap'] > 0 ? '+'.$row['position_gap'] : $row['position_gap'] }}
                                            </span>
                                            <p class="mt-0.5 text-xs text-gray-400">{{ __('positions, market vs near') }}</p>
                                        @elseif ($row['gap_state'] === 'market_not_found')
                                            <span class="text-gray-400">{{ __('Market not seen') }}</span>
                                        @elseif ($row['gap_state'] === 'near_not_found')
                                            <span class="text-gray-400">{{ __('Near not seen') }}</span>
                                        @elseif ($row['gap_state'] === 'not_found_both')
                                            <span class="text-gray-400">{{ __('Not seen in either sample') }}</span>
                                        @elseif ($row['gap_state'] === 'measurement_failed')
                                            <span class="text-gray-400">{{ __('Measurement failed') }}</span>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        @if ($row['trend'] === \App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService::TREND_UP)
                                            <span class="inline-flex rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-medium text-green-800 dark:bg-green-500/20 dark:text-green-300">▲ {{ __('Up') }}</span>
                                        @elseif ($row['trend'] === \App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService::TREND_DOWN)
                                            <span class="inline-flex rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">▼ {{ __('Down') }}</span>
                                        @elseif ($row['trend'] === \App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService::TREND_UNCHANGED)
                                            <span class="inline-flex rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-300">= {{ __('Unchanged') }}</span>
                                        @else
                                            <span class="text-gray-400">{{ __('Not enough history') }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-gray-500 dark:text-gray-400">
                                        {{ $row['last_checked'] !== null ? \Illuminate\Support\Carbon::parse($row['last_checked'])->diffForHumans() : '—' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Top competitors observed') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Businesses that repeatedly appeared in the same local search samples, derived from the measurements only. Presence is per current tracked search, separately for each origin.') }}</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-gray-950/10 bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">{{ __('Business') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Near presence') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Market presence') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Rating') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Reviews') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-950/5 dark:divide-white/5">
                            @forelse ($summary['competitors'] as $competitor)
                                <tr>
                                    <td class="px-4 py-3">
                                        <span class="font-medium text-gray-950 dark:text-white">{{ $competitor['business_name'] }}</span>
                                        <p class="mt-0.5 text-xs text-gray-400">{{ $competitor['location_name'] }}</p>
                                    </td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">
                                        {{ $competitor['near_presence'] }} {{ __('of') }} {{ $competitor['tracked_terms'] }} {{ trans_choice('search|searches', $competitor['tracked_terms']) }}
                                        @if ($competitor['near_best_position'] !== null)
                                            <p class="mt-0.5 text-xs text-gray-400">{{ __('best observed') }} #{{ $competitor['near_best_position'] }}</p>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">
                                        {{ $competitor['market_presence'] }} {{ __('of') }} {{ $competitor['tracked_terms'] }} {{ trans_choice('search|searches', $competitor['tracked_terms']) }}
                                        @if ($competitor['market_best_position'] !== null)
                                            <p class="mt-0.5 text-xs text-gray-400">{{ __('best observed') }} #{{ $competitor['market_best_position'] }}</p>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $competitor['rating_value'] !== null ? number_format($competitor['rating_value'], 1) : '—' }}</td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $competitor['votes_count'] ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="px-4 py-6 text-center text-sm text-gray-400">
                                        {{ __('No recurring competitors observed yet — more measurements are needed.') }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        @if (count($summary['competitive_growth']['top_opportunities'] ?? []) > 0)
            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                    <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Competitive growth') }}</h2>
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Where competitors win and what differences Greplio can actually observe — no ranking-causation claims.') }}</p>
                </div>
                <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                    @forelse (array_slice($summary['competitive_growth']['top_opportunities'] ?? [], 0, 5) as $opportunity)
                        <div class="px-4 py-3">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $opportunity['location_name'] }} — {{ $opportunity['query'] }}</p>
                                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', $opportunity['gap_type']) }}</span>
                                @if ($opportunity['already_handled'])
                                    <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300">{{ __('Greplio already handling') }}</span>
                                @endif
                            </div>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ __('Near') }}: {{ $opportunity['near_position'] !== null ? '#'.$opportunity['near_position'] : '-' }} ·
                                {{ __('Market') }}: {{ $opportunity['market_position'] !== null ? '#'.$opportunity['market_position'] : '-' }} ·
                                {{ __('Gap') }}: {{ $opportunity['position_gap'] ?? '-' }} ·
                                {{ __('Market trend') }}: {{ str_replace('_', ' ', $opportunity['market_trend']) }}
                            </p>
                            @if (($opportunity['observable_differences']['rating_difference'] ?? null) !== null)
                                <p class="mt-0.5 text-xs text-gray-400">Rating difference vs top competitor: {{ $opportunity['observable_differences']['rating_difference'] }}</p>
                            @endif
                        </div>
                    @empty
                        <div class="px-4 py-3 text-sm text-gray-400">{{ __('No competitive opportunities with fresh evidence yet.') }}</div>
                    @endforelse
                </div>
            </div>
        @endif
    </div>
    @endif
</x-filament-panels::page>
