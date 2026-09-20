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
                            wire:click="mountAction('reviewLocation', { locationId: {{ $row['location_id'] }} })"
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
                            <td class="px-4 py-3 text-gray-500 dark:text-gray-400">
                                {{ $row['last_checked_label'] }}
                                <button
                                    type="button"
                                    wire:click.stop="mountAction('reviewLocation', { locationId: {{ $row['location_id'] }} })"
                                    class="mt-1 block text-xs font-medium text-primary-600 hover:underline dark:text-primary-400"
                                >{{ __('Review details') }}</button>
                            </td>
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
                    wire:click="mountAction('reviewLocation', { locationId: {{ $row['location_id'] }} })"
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
