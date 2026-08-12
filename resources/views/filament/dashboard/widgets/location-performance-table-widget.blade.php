@php
    $data = $this->tableData();
    $cards = $data['cards'] ?? [];
    $statusLine = $data['status_line'] ?? '';
    $periods = $this->periodColumns();
    $tenant = \Filament\Facades\Filament::getTenant();
@endphp

<x-filament-widgets::widget>
    <div class="space-y-6" data-greplio-period-matrix-widget>
            @if ($statusLine)
                <div class="flex items-start gap-2 text-sm text-gray-600 dark:text-gray-300">
                    <span class="mt-0.5 flex h-2 w-2 shrink-0 rounded-full bg-teal-500 dark:bg-teal-400"></span>
                    <span>{{ $statusLine }}</span>
                </div>
            @endif

            @if (count($cards) === 0)
                <div class="rounded-md bg-gray-50 px-4 py-8 text-center text-sm text-gray-500 dark:bg-gray-950 dark:text-gray-400">
                    {{ __('No locations yet. Add a location to see performance data.') }}
                </div>
            @else
                @foreach ($cards as $card)
                    @php
                        $isRollup = ($card['location_id'] ?? null) === null;
                        $locationUrl = $isRollup
                            ? \App\Filament\Dashboard\Pages\Overview::getUrl(tenant: $tenant)
                            : \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl(
                                'view',
                                ['record' => $card['location_uuid']],
                                tenant: $tenant,
                            );
                    @endphp

                    <x-filament::section data-greplio-performance-card>
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                                        {{ $card['location_name'] }}
                                    </h2>
                                    @if ($card['city'])
                                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $card['city'] }}</span>
                                    @endif
                                </div>

                                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                                    {{ __('Rating') }}
                                    <span class="font-semibold text-gray-900 dark:text-white">
                                        {{ $this->currentRating($card['current_rating'] ?? null) }}
                                    </span>
                                    ·
                                    {{ __('Reviews') }}
                                    <span class="font-semibold text-gray-900 dark:text-white">
                                        {{ number_format((int) ($card['total_reviews'] ?? 0)) }}
                                    </span>
                                    ·
                                    {{ __('Open risks') }}
                                    <span @class([
                                        'font-semibold',
                                        'text-red-600 dark:text-red-400' => ($card['open_risk_alerts'] ?? 0) > 0,
                                        'text-gray-900 dark:text-white' => ($card['open_risk_alerts'] ?? 0) === 0,
                                    ])>
                                        {{ $card['open_risk_alerts'] ?? 0 }}
                                    </span>
                                    ·
                                    {{ __('Pending drafts') }}
                                    <span @class([
                                        'font-semibold',
                                        'text-amber-600 dark:text-amber-400' => ($card['pending_reply_drafts'] ?? 0) > 0,
                                        'text-gray-900 dark:text-white' => ($card['pending_reply_drafts'] ?? 0) === 0,
                                    ])>
                                        {{ $card['pending_reply_drafts'] ?? 0 }}
                                    </span>
                                </p>

                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    {{ __('Unanswered') }}
                                    <span class="font-medium">{{ $card['unanswered_reviews'] ?? 0 }}</span>
                                    ·
                                    {{ __('SEO/Event drafts') }}
                                    <span class="font-medium">{{ $card['pending_seo_drafts'] ?? 0 }}</span>
                                </p>
                            </div>

                            <a
                                href="{{ $locationUrl }}"
                                class="inline-flex shrink-0 items-center justify-center rounded-md px-3 py-1.5 text-sm font-medium text-teal-600 ring-1 ring-teal-200 transition hover:bg-teal-50 dark:text-teal-400 dark:ring-teal-800 dark:hover:bg-teal-950"
                            >
                                {{ __('Open') }}
                            </a>
                        </div>

                        <div class="mt-4 overflow-hidden rounded-lg ring-1 ring-gray-200 dark:ring-gray-800">
                            <table class="w-full table-fixed border-collapse text-sm" data-greplio-period-matrix-table>
                                <thead class="bg-gray-50 dark:bg-gray-950">
                                    <tr>
                                        <th class="px-3 py-2 text-left text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">
                                            {{ __('Metric') }}
                                        </th>
                                        @foreach ($periods as $period)
                                            <th class="px-2 py-2 text-right text-xs font-semibold text-gray-500 dark:text-gray-400">
                                                {{ $period['label'] }}
                                            </th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($this->metricRows() as $row)
                                        @if (isset($row['group']))
                                            <tr class="bg-gray-50/70 dark:bg-gray-950/40">
                                                <td colspan="6" class="px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                                    {{ $row['group'] }}
                                                </td>
                                            </tr>
                                        @else
                                            @php
                                                $labelKey = $row['key'];
                                            @endphp
                                            <tr>
                                                <td class="break-words px-3 py-2 text-sm text-gray-700 dark:text-gray-300">
                                                    {{ $row['label'] }}
                                                </td>
                                                @foreach ($periods as $period)
                                                    @php
                                                        $periodMetric = $card['metrics'][$period['key']] ?? [];
                                                    @endphp
                                                    <td class="px-2 py-2 text-right text-sm {{ $this->metricTone($periodMetric, $labelKey) }}">
                                                        {{ $this->metricCell($periodMetric, $labelKey) }}
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-filament::section>
                @endforeach
            @endif
    </div>
</x-filament-widgets::widget>
