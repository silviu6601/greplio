@php
    $data = $this->work();
    $value = $data['value'] ?? [];
    $attention = $data['attention'] ?? [];
    $monthlyUrl = $data['monthly_review_url'] ?? null;
    $summaryUrl = $data['summary_url'] ?? null;
    $detailedAnalyticsUrl = $data['detailed_analytics_url'] ?? null;
    $comparisonUrl = $data['location_comparison_url'] ?? null;
    $singleLocation = (bool) ($attention['is_single_location'] ?? false);
@endphp

<x-filament-widgets::widget>
    @if (! empty($data))
        <div class="grid gap-6 lg:grid-cols-2" data-greplio-work>
            <x-filament::section>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('What Greplio did for you') }}</h2>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $value['period_label'] ?? '' }}</p>

                @if (($value['has_items'] ?? false) === true)
                    <ul class="mt-4 grid gap-3 sm:grid-cols-2">
                        @foreach ($value['items'] as $item)
                            <li class="rounded-lg bg-gray-50 px-3 py-2.5 dark:bg-gray-950">
                                <a href="{{ $item['url'] }}" class="block focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-600">
                                    <span class="block text-xl font-semibold text-gray-950 dark:text-white">{{ $item['value'] }}</span>
                                    <span class="block text-sm text-gray-600 dark:text-gray-300">{{ $item['label'] }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                        {{ __('No new prepared work in :period. Greplio keeps monitoring and will prepare replies and posts when there is something worth acting on.', ['period' => strtolower($value['period_label'] ?? __('this period'))]) }}
                    </p>
                @endif

                @if ($summaryUrl !== null)
                    <a href="{{ $summaryUrl }}" class="mt-4 inline-flex items-center gap-1.5 text-sm font-medium text-teal-700 hover:text-teal-600 dark:text-teal-400">
                        {{ __('See your latest summary') }}
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                @endif
            </x-filament::section>

            <x-filament::section>
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                        {{ $singleLocation ? __('Signals to look at') : __('Locations needing attention') }}
                    </h2>
                    <a
                        href="{{ \App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource::getUrl('index', [], true, 'dashboard', tenant: \Filament\Facades\Filament::getTenant()) }}"
                        class="text-sm font-medium text-teal-700 hover:text-teal-600 dark:text-teal-400"
                    >
                        {{ __('View all attention items') }}
                    </a>
                </div>

                @if ($singleLocation)
                    @if (count($attention['signals'] ?? []) > 0)
                        <ul class="mt-4 space-y-2">
                            @foreach ($attention['signals'] as $signal)
                                <li>
                                    <a href="{{ $signal['url'] }}" class="flex items-start justify-between gap-3 rounded-lg bg-gray-50 px-3 py-2.5 text-sm text-gray-800 ring-1 ring-gray-200 hover:bg-gray-100 dark:bg-gray-950 dark:text-gray-200 dark:ring-gray-800 dark:hover:bg-gray-900">
                                        <span>{{ $signal['text'] }}</span>
                                        <span class="shrink-0 text-xs font-medium text-teal-700 dark:text-teal-400">{{ __('Open') }}</span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                            {{ __('Nothing needs your attention right now. Greplio is monitoring this business and will flag changes that matter.') }}
                        </p>
                    @endif
                @elseif (($attention['has_rows'] ?? false) === true)
                    <ul class="mt-4 space-y-2">
                        @foreach ($attention['rows'] as $row)
                            <li class="flex items-start justify-between gap-3 rounded-lg bg-gray-50 px-3 py-2.5 ring-1 ring-gray-200 dark:bg-gray-950 dark:ring-gray-800">
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $row['location_name'] }}</p>
                                    <p class="mt-0.5 text-sm {{ $row['tone'] === 'danger' ? 'text-red-700 dark:text-red-400' : 'text-amber-700 dark:text-amber-400' }}">
                                        {{ $row['reason'] }}
                                    </p>
                                </div>
                                <a href="{{ $row['url'] }}" class="shrink-0 self-center rounded-md px-3 py-1.5 text-sm font-medium text-teal-700 ring-1 ring-teal-600/20 hover:bg-teal-50 dark:text-teal-400 dark:ring-teal-400/30 dark:hover:bg-teal-500/10">
                                    {{ __('Open') }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    <a href="{{ $attention['view_all_url'] ?? '#' }}" class="mt-4 inline-flex items-center gap-1.5 text-sm font-medium text-teal-700 hover:text-teal-600 dark:text-teal-400">
                        {{ __('View all locations') }}
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                @else
                    <p class="mt-4 text-sm text-gray-600 dark:text-gray-300">
                        {{ __('Every location is steady. Nothing needs your attention right now.') }}
                    </p>
                    <a href="{{ $attention['view_all_url'] ?? '#' }}" class="mt-4 inline-flex items-center gap-1.5 text-sm font-medium text-teal-700 hover:text-teal-600 dark:text-teal-400">
                        {{ __('View all locations') }}
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                @endif
            </x-filament::section>
        </div>

        <div class="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-gray-50 px-4 py-3 ring-1 ring-gray-200 dark:bg-white/5 dark:ring-white/10" data-greplio-report-entry>
            <div>
                @if ($monthlyUrl !== null)
                    <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $this->monthlyEntryLabel() }}</p>
                @else
                    <p class="text-sm font-medium text-gray-900 dark:text-white">{{ __('Your latest Greplio summary') }}</p>
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ $monthlyUrl ?? $summaryUrl }}" class="text-sm font-medium text-teal-700 hover:text-teal-600 dark:text-teal-400">
                    {{ $monthlyUrl !== null ? __('Open review') : __('Open summary') }}
                </a>
                @if ($detailedAnalyticsUrl !== null)
                    <a href="{{ $detailedAnalyticsUrl }}" class="text-sm text-gray-600 underline-offset-2 hover:underline dark:text-gray-300">
                        {{ __('View detailed analytics') }}
                    </a>
                @endif
                @if ($comparisonUrl !== null && ! $singleLocation)
                    <a href="{{ $comparisonUrl }}" class="text-sm text-gray-600 underline-offset-2 hover:underline dark:text-gray-300">
                        {{ __('Compare locations') }}
                    </a>
                @endif
            </div>
        </div>
    @endif
</x-filament-widgets::widget>
