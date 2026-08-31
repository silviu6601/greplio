<x-filament-panels::page>
    @php $summary = $this->summary(); @endphp
    <div class="space-y-6">
        <div class="rounded-lg border border-gray-950/10 bg-white px-4 py-3 text-sm text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
            {{ __('Observed positions come from sampled local Google search results around your business area at a specific time. They are not your exact Google ranking — local search results vary by searcher location, time, device, and personalization.') }}
        </div>

        @if (! $summary['measured'])
            <div class="rounded-lg border border-gray-950/10 bg-white px-6 py-10 text-center dark:border-white/10 dark:bg-white/5">
                <x-heroicon-o-magnifying-glass class="mx-auto h-10 w-10 text-gray-400 dark:text-gray-500" />
                <h2 class="mt-3 text-base font-semibold text-gray-950 dark:text-white">{{ __('Local visibility hasn\'t been measured yet.') }}</h2>
                <p class="mx-auto mt-1 max-w-2xl text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Greplio will track selected local searches for your locations once visibility scanning is enabled and run. No positions are estimated — only real observations are shown.') }}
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
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Seen in local results') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $summary['found_searches'] }}/{{ $summary['tracked_searches'] }}</p>
                </div>
                <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Average observed position') }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">
                        {{ $summary['average_observed_position'] !== null ? $summary['average_observed_position'] : __('—') }}
                    </p>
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
                                <th class="px-4 py-3 font-medium">{{ __('Observed position') }}</th>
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
                                        @if ($row['origin_label'])
                                            <p class="mt-0.5 text-xs text-gray-400">{{ $row['origin_label'] }}</p>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        @if (! $row['has_snapshot'])
                                            <span class="text-gray-400">{{ __('Not measured yet') }}</span>
                                        @elseif ($row['observed_position'] !== null)
                                            <span class="font-semibold text-gray-950 dark:text-white">#{{ $row['observed_position'] }}</span>
                                        @else
                                            <span class="inline-flex rounded-full bg-gray-100 px-2.5 py-0.5 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-300">
                                                {{ __('Not found in this sample') }}
                                            </span>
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
                    <p class="mt-0.5 text-xs text-gray-400">{{ __('Businesses that repeatedly appeared in the same local search samples, derived from the measurements only.') }}</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-gray-950/10 bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">{{ __('Business') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Appears across') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Observed positions') }}</th>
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
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">{{ $competitor['appears_across'] }} {{ trans_choice('search|searches', $competitor['appears_across']) }}</td>
                                    <td class="px-4 py-3 text-gray-700 dark:text-gray-300">
                                        @if ($competitor['best_position'] === $competitor['worst_position'])
                                            #{{ $competitor['best_position'] }}
                                        @else
                                            #{{ $competitor['best_position'] }}–#{{ $competitor['worst_position'] }}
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
    </div>
</x-filament-panels::page>
