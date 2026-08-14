@php
    $data = $this->tableData();
    $cards = $data['cards'] ?? [];
    $statusLine = $data['status_line'] ?? '';
    $periods = $this->periodColumns();
    $tenant = \Filament\Facades\Filament::getTenant();
    $topMatrixCard = $cards[0] ?? null;
@endphp

<x-filament-widgets::widget>
    <div class="space-y-6" data-greplio-dashboard-simplified>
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
            @if ($topMatrixCard)
                <x-filament::section data-greplio-top-matrix>
                    <div class="mb-3">
                        <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                            {{ $topMatrixCard['location_name'] }}
                        </h2>
                        <p class="text-sm text-gray-500 dark:text-gray-400">
                            {{ __('Performance across every accessible location.') }}
                        </p>
                    </div>

                    <div class="overflow-hidden rounded-lg ring-1 ring-gray-200 dark:ring-gray-800">
                        <table class="w-full table-fixed border-collapse text-sm" data-greplio-period-matrix-table data-greplio-all-locations-matrix-table>
                            <thead class="bg-gray-50 dark:bg-gray-950">
                                <tr>
                                    <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wide text-gray-900 dark:text-white">
                                        {{ __('Metric') }}
                                    </th>
                                    @foreach ($periods as $period)
                                        <th
                                            class="px-2 py-2 text-right text-xs font-bold tracking-wide text-gray-900 dark:text-white"
                                            title="{{ $period['tooltip'] }}"
                                            aria-label="{{ $period['tooltip'] }}"
                                        >
                                            {{ $period['label'] }}
                                        </th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($this->metricRows() as $row)
                                        @if (isset($row['group']))
                                            <tr>
                                                <td
                                                    colspan="6"
                                                    class="border-t border-gray-200 bg-gray-100 px-3 py-2.5 text-xs font-bold uppercase tracking-wider text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                                                    @if (isset($row['tooltip']))
                                                        title="{{ $row['tooltip'] }}"
                                                        aria-label="{{ $row['tooltip'] }}"
                                                    @endif
                                                >
                                                    {{ $row['group'] }}
                                                </td>
                                            </tr>
                                    @else
                                        @php
                                            $labelKey = $row['key'];
                                        @endphp
                                        <tr>
                                            <td class="break-words px-3 py-2 text-sm text-gray-700 dark:text-gray-300">
                                                <span title="{{ $row['tooltip'] }}" aria-label="{{ $row['tooltip'] }}">{{ $row['label'] }}</span>
                                            </td>
                                            @foreach ($periods as $period)
                                                @php
                                                    $periodMetric = $topMatrixCard['metrics'][$period['key']] ?? [];
                                                    $cellValue = $this->metricCell($periodMetric, $labelKey);
                                                @endphp
                                                <td
                                                    class="px-2 py-2 text-right text-sm {{ $this->metricTone($periodMetric, $labelKey) }}"
                                                    @if ($cellValue === $this::UNAVAILABLE)
                                                        title="{{ $row['tooltip'] }}"
                                                        aria-label="{{ $row['tooltip'] }}"
                                                    @endif
                                                >
                                                    {{ $cellValue }}
                                                </td>
                                            @endforeach
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-filament::section>
            @endif

            <x-filament::section data-greplio-location-summary>
                <div class="mb-3">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                        {{ __('Location summary') }}
                    </h2>
                </div>

                <div class="overflow-hidden rounded-lg ring-1 ring-gray-200 dark:ring-gray-800">
                    <table class="w-full table-fixed border-collapse text-xs sm:text-sm" data-greplio-location-summary-table>
                        <thead class="bg-gray-50 dark:bg-gray-950">
                            <tr>
                                <th class="px-2 py-2 text-left font-semibold text-gray-500 dark:text-gray-400 sm:px-3" title="{{ __('Monitored location or all-location rollup.') }}">{{ __('Location') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Latest Google rating.') }}">{{ __('Rating') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Latest Google total review count.') }}">{{ __('Reviews') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('New synced reviews in the last rolling 7 days.') }}">{{ __('7d reviews') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('One-star plus two-star reviews in the last rolling 7 days.') }}">{{ __('7d low-star') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Open risk alerts for this location.') }}">{{ __('Open risks') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Synced reviews still awaiting a reply.') }}">{{ __('Unanswered') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Reply drafts still needing review.') }}">{{ __('Drafts') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Pending SEO suggestions and event drafts.') }}">{{ __('SEO/Event') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Current total QR scans.') }}">{{ __('QR') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Current total review invitations sent.') }}">{{ __('Invites') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Published post tracking is not available yet.') }}">{{ __('Posts') }}</th>
                                <th class="px-2 py-2 text-right font-semibold text-gray-500 dark:text-gray-400" title="{{ __('Open location details.') }}">{{ __('Open') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($cards as $card)
                                @php
                                    $isRollup = ($card['location_id'] ?? null) === null;
                                    $ratingValue = $card['current_rating'] ?? null;
                                    $reviewsValue = $card['total_reviews'] ?? null;
                                    $locationUrl = $isRollup
                                        ? \App\Filament\Dashboard\Pages\Overview::getUrl(tenant: $tenant)
                                        : \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl(
                                            'view',
                                            ['record' => $card['location_uuid']],
                                            tenant: $tenant,
                                        );
                                @endphp

                                <tr data-greplio-location-summary-row data-greplio-location-id="{{ $card['location_id'] ?? 'all' }}">
                                    <td class="px-2 py-2 align-top text-gray-900 dark:text-white sm:px-3">
                                        <div class="font-medium">{{ $card['location_name'] }}</div>
                                        @if ($card['city'])
                                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $card['city'] }}</div>
                                        @endif
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right font-medium',
                                        'text-gray-400 dark:text-gray-500' => $ratingValue === null,
                                        'text-gray-900 dark:text-white' => $ratingValue !== null,
                                    ])
                                        @if ($ratingValue === null)
                                            title="{{ __('Latest Google rating is unavailable until profile data is synced.') }}"
                                            aria-label="{{ __('Latest Google rating is unavailable until profile data is synced.') }}"
                                        @endif
                                    >
                                        {{ $this->currentRating($ratingValue) }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-gray-400 dark:text-gray-500' => $reviewsValue === null,
                                        'text-gray-700 dark:text-gray-300' => $reviewsValue !== null,
                                    ])
                                        @if ($reviewsValue === null)
                                            title="{{ __('Latest Google review count is unavailable until profile data is synced.') }}"
                                            aria-label="{{ __('Latest Google review count is unavailable until profile data is synced.') }}"
                                        @endif
                                    >
                                        {{ $reviewsValue === null
                                            ? $this::UNAVAILABLE
                                            : number_format((int) $reviewsValue) }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-emerald-600 dark:text-emerald-400 font-medium' => ($card['reviews_last_7d'] ?? 0) > 0,
                                        'text-gray-700 dark:text-gray-300' => ($card['reviews_last_7d'] ?? 0) === 0,
                                    ])>
                                        {{ $this->signedCount((int) ($card['reviews_last_7d'] ?? 0)) }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-orange-600 dark:text-orange-400 font-medium' => ($card['low_star_last_7d'] ?? 0) > 0,
                                        'text-gray-700 dark:text-gray-300' => ($card['low_star_last_7d'] ?? 0) === 0,
                                    ])>
                                        {{ $card['low_star_last_7d'] ?? 0 }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-red-600 dark:text-red-400 font-medium' => ($card['open_risk_alerts'] ?? 0) > 0,
                                        'text-gray-700 dark:text-gray-300' => ($card['open_risk_alerts'] ?? 0) === 0,
                                    ])>
                                        {{ $card['open_risk_alerts'] ?? 0 }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-orange-600 dark:text-orange-400 font-medium' => ($card['unanswered_reviews'] ?? 0) > 0,
                                        'text-gray-700 dark:text-gray-300' => ($card['unanswered_reviews'] ?? 0) === 0,
                                    ])>
                                        {{ $card['unanswered_reviews'] ?? 0 }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-orange-600 dark:text-orange-400 font-medium' => ($card['pending_reply_drafts'] ?? 0) > 0,
                                        'text-gray-700 dark:text-gray-300' => ($card['pending_reply_drafts'] ?? 0) === 0,
                                    ])>
                                        {{ $card['pending_reply_drafts'] ?? 0 }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-blue-600 dark:text-blue-400 font-medium' => ($card['seo_event_count'] ?? 0) > 0,
                                        'text-gray-700 dark:text-gray-300' => ($card['seo_event_count'] ?? 0) === 0,
                                    ])>
                                        {{ $card['seo_event_count'] ?? 0 }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-emerald-600 dark:text-emerald-400 font-medium' => ($card['qr_total_scans'] ?? 0) > 0,
                                        'text-gray-700 dark:text-gray-300' => ($card['qr_total_scans'] ?? 0) === 0,
                                    ])>
                                        {{ $card['qr_total_scans'] ?? 0 }}
                                    </td>
                                    <td @class([
                                        'px-2 py-2 text-right',
                                        'text-emerald-600 dark:text-emerald-400 font-medium' => ($card['invites_sent'] ?? 0) > 0,
                                        'text-gray-700 dark:text-gray-300' => ($card['invites_sent'] ?? 0) === 0,
                                    ])>
                                        {{ $card['invites_sent'] ?? 0 }}
                                    </td>
                                    <td
                                        class="px-2 py-2 text-right {{ ($card['posts_posted'] ?? null) === null ? 'text-gray-400 dark:text-gray-500' : 'text-gray-700 dark:text-gray-300' }}"
                                        @if (($card['posts_posted'] ?? null) === null)
                                            title="{{ __('Published post tracking is not available yet.') }}"
                                            aria-label="{{ __('Published post tracking is not available yet.') }}"
                                        @endif
                                    >
                                        {{ $this->dashIfNull($card['posts_posted'] ?? null) }}
                                    </td>
                                    <td class="px-2 py-2 text-right sm:px-3">
                                        <a
                                            href="{{ $locationUrl }}"
                                            class="font-medium text-teal-600 hover:text-teal-700 dark:text-teal-400 dark:hover:text-teal-300"
                                        >
                                            {{ __('Open') }}
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-filament::section>

            <div data-greplio-location-details-heading>
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                    {{ __('Location details') }}
                </h2>
            </div>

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

                @if (! $isRollup)
                    <x-filament::section data-greplio-performance-card>
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">
                                        {{ $card['location_name'] }}
                                    </h2>
                                    @if ($card['city'])
                                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $card['city'] }}</span>
                                    @endif
                                </div>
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
                                        <th class="px-3 py-2 text-left text-xs font-bold uppercase tracking-wide text-gray-900 dark:text-white">
                                            {{ __('Metric') }}
                                        </th>
                                        @foreach ($periods as $period)
                                            <th
                                                class="px-2 py-2 text-right text-xs font-bold tracking-wide text-gray-900 dark:text-white"
                                                title="{{ $period['tooltip'] }}"
                                                aria-label="{{ $period['tooltip'] }}"
                                            >
                                                {{ $period['label'] }}
                                            </th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                                    @foreach ($this->metricRows() as $row)
                                        @if (isset($row['group']))
                                        <tr>
                                            <td
                                                colspan="6"
                                                class="border-t border-gray-200 bg-gray-100 px-3 py-2.5 text-xs font-bold uppercase tracking-wider text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                                                    @if (isset($row['tooltip']))
                                                        title="{{ $row['tooltip'] }}"
                                                        aria-label="{{ $row['tooltip'] }}"
                                                    @endif
                                                >
                                                    {{ $row['group'] }}
                                                </td>
                                            </tr>
                                        @else
                                            @php
                                                $labelKey = $row['key'];
                                            @endphp
                                            <tr>
                                                <td class="break-words px-3 py-2 text-sm text-gray-700 dark:text-gray-300">
                                                    <span title="{{ $row['tooltip'] }}" aria-label="{{ $row['tooltip'] }}">{{ $row['label'] }}</span>
                                                </td>
                                                @foreach ($periods as $period)
                                                    @php
                                                        $periodMetric = $card['metrics'][$period['key']] ?? [];
                                                        $cellValue = $this->metricCell($periodMetric, $labelKey);
                                                    @endphp
                                                    <td
                                                        class="px-2 py-2 text-right text-sm {{ $this->metricTone($periodMetric, $labelKey) }}"
                                                        @if ($cellValue === $this::UNAVAILABLE)
                                                            title="{{ $row['tooltip'] }}"
                                                            aria-label="{{ $row['tooltip'] }}"
                                                        @endif
                                                    >
                                                        {{ $cellValue }}
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endif
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </x-filament::section>
                @endif
            @endforeach
        @endif
    </div>
</x-filament-widgets::widget>
