@php
    $data = $this->tableData();
    $rows = $data['rows'] ?? [];
    $hasRows = count($rows) > 0;
@endphp

<x-filament-widgets::widget>
    <x-filament::section>
        <div class="space-y-4">
            {{-- Period selector --}}
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('Period') }}:</span>
                @foreach ($this->periodOptions() as $option)
                    <button
                        wire:click="changePeriod('{{ $option['value'] }}')"
                        @class([
                            'rounded-md px-3 py-1.5 text-sm font-medium transition',
                            'bg-teal-600 text-white shadow-sm' => $this->period === $option['value'],
                            'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:hover:bg-gray-700' => $this->period !== $option['value'],
                        ])
                    >
                        {{ $option['label'] }}
                    </button>
                @endforeach
            </div>

            {{-- Table --}}
            @if ($hasRows)
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-800">
                        <thead>
                            <tr class="bg-gray-50 text-left dark:bg-gray-950">
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Location') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Rating') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Change') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Reviews') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Growth') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">1★</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">2★</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">3★</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">4★</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">5★</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Risks') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Unanswered') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Drafts') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('SEO') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200">{{ __('Reported') }}</th>
                                <th class="px-3 py-2 font-semibold text-gray-700 dark:text-gray-200"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-800">
                            @foreach ($rows as $row)
                                @php
                                    $isRollup = ($row['location_id'] ?? null) === null;
                                    $rating = $row['rating'];
                                    $ratingPrev = $row['rating_previous'];
                                    $totalReviews = $row['total_reviews'];
                                    $periodCount = $row['period_review_count'];
                                    $starCounts = $row['star_counts'] ?? [];
                                    $locationUrl = $isRollup
                                        ? null
                                        : \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl('view', ['record' => $row['location_id']], tenant: \Filament\Facades\Filament::getTenant());
                                @endphp
                                <tr @class([
                                    'bg-gray-50/50 dark:bg-gray-950/30' => $isRollup,
                                    'font-semibold' => $isRollup,
                                ])>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-900 dark:text-white">
                                        <div>{{ $row['location_name'] }}</div>
                                        @if ($row['city'])
                                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $row['city'] }}</div>
                                        @endif
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-900 dark:text-white">
                                        {{ $rating !== null ? number_format((float) $rating, 2) : '—' }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 {{ str_starts_with($this->ratingChange($rating, $ratingPrev), '+') ? 'text-emerald-600 dark:text-emerald-400' : (str_starts_with($this->ratingChange($rating, $ratingPrev), '-') ? 'text-red-600 dark:text-red-400' : 'text-gray-500') }}">
                                        {{ $this->ratingChange($rating, $ratingPrev) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-900 dark:text-white">
                                        {{ number_format((int) $totalReviews) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-emerald-600 dark:text-emerald-400">
                                        {{ $this->reviewGrowth($periodCount, $row['total_reviews_previous']) }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-400">{{ $this->starCount($starCounts, 1) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-400">{{ $this->starCount($starCounts, 2) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-400">{{ $this->starCount($starCounts, 3) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-400">{{ $this->starCount($starCounts, 4) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-gray-600 dark:text-gray-400">{{ $this->starCount($starCounts, 5) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 {{ ($row['open_risk_alerts'] ?? 0) > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-gray-500' }}">
                                        {{ $row['open_risk_alerts'] ?? 0 }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 {{ ($row['unanswered_reviews'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400 font-medium' : 'text-gray-500' }}">
                                        {{ $row['unanswered_reviews'] ?? 0 }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 {{ ($row['pending_reply_drafts'] ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400 font-medium' : 'text-gray-500' }}">
                                        {{ $row['pending_reply_drafts'] ?? 0 }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 {{ ($row['pending_seo_suggestions'] ?? 0) > 0 ? 'text-blue-600 dark:text-blue-400 font-medium' : 'text-gray-500' }}">
                                        {{ $row['pending_seo_suggestions'] ?? 0 }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 {{ ($row['period_reported_1star'] ?? 0) > 0 ? 'text-red-600 dark:text-red-400 font-medium' : 'text-gray-500' }}">
                                        {{ $row['period_reported_1star'] ?? 0 }}
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2">
                                        @if ($locationUrl)
                                            <a href="{{ $locationUrl }}" class="text-sm font-medium text-teal-600 hover:underline dark:text-teal-400">{{ __('Open') }}</a>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="rounded-md bg-gray-50 px-4 py-8 text-center text-sm text-gray-500 dark:bg-gray-950 dark:text-gray-400">
                    {{ __('No locations yet. Add a location to see performance data.') }}
                </div>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
