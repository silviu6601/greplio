<x-filament-panels::page>
    @php $scan = $this->scan(); @endphp

    <div class="greplio-page">
        @livewire(\App\Livewire\LocationAnalysisStatus::class, ['locationId' => (int) $this->locationId], key('analysis-status'))
        @if ($scan === null)
            @include('filament.dashboard.location.partials.no-check')
        @else
            {{ $this->table }}

            @php
                $rows = collect($scan['points'])->sortBy([['row', 'asc'], ['column', 'asc']])->groupBy('row');
                $columns = (int) ($scan['grid']['columns'] ?? 3);
                $countryCode = strtoupper((string) ($scan['configuration']['country'] ?? $scan['configuration']['country_code'] ?? 'US'));
                $metric = in_array($countryCode, ['RO', 'DE', 'FR', 'ES', 'IT', 'PT', 'NL', 'PL', 'AT', 'BE', 'BG', 'CZ', 'DK', 'FI', 'GR', 'HU', 'IE', 'SE'], true);
                $radiusMeters = (float) ($scan['radius_meters'] ?? 0);
                $distance = $metric ? $radiusMeters / 1000 : $radiusMeters / 1609.344;
                $unit = $metric ? __('km') : __('miles');
                $usable = collect($scan['points'])->where('status', '!=', 'provider_failure');
                $top3 = $usable->filter(fn (array $p): bool => $p['position'] !== null && $p['position'] <= 3)->count();
                $top10 = $usable->filter(fn (array $p): bool => $p['position'] !== null && $p['position'] <= 10)->count();
                $best = $usable->whereNotNull('position')->min('position');
            @endphp
            <div id="map-grid" class="scroll-mt-24">
            <x-greplio.section :title="__('Your position for “:search”', ['search' => $scan['keyword']])" :note="__('Each square is one place a customer could search from, arranged north to south, within about :distance :unit of you. Measured :date.', ['distance' => number_format($distance, 1), 'unit' => $unit, 'date' => \Illuminate\Support\Carbon::parse($scan['observed_at'])->isoFormat('LL')])">
                <div class="grid grid-cols-2 gap-2 sm:grid-cols-4" aria-label="{{ __('Measurement summary') }}">
                    <div class="p-2">
                        <p class="greplio-supporting">{{ __('Top three') }}</p>
                        <p class="font-semibold text-gray-950 dark:text-white">{{ __(':top of :total points', ['top' => $top3, 'total' => $usable->count()]) }}</p>
                    </div>
                    <div class="p-2">
                        <p class="greplio-supporting">{{ __('Top ten') }}</p>
                        <p class="font-semibold text-gray-950 dark:text-white">{{ __(':top of :total points', ['top' => $top10, 'total' => $usable->count()]) }}</p>
                    </div>
                    <div class="p-2">
                        <p class="greplio-supporting">{{ __('Best position') }}</p>
                        <p class="font-semibold text-gray-950 dark:text-white">{{ $best === null ? __('Not shown') : '#'.$best }}</p>
                    </div>
                    <div class="p-2">
                        <p class="greplio-supporting">{{ __('Checked area') }}</p>
                        <p class="font-semibold text-gray-950 dark:text-white">{{ __(':distance :unit', ['distance' => number_format($distance, 1), 'unit' => $unit]) }}</p>
                    </div>
                </div>
                <div class="grid gap-1" style="grid-template-columns: repeat({{ $columns }}, minmax(0, 1fr))">
                    @foreach ($rows->flatten(1) as $point)
                        @php
                            $failed = ($point['status'] ?? null) === 'provider_failure';
                            $position = $point['position'];
                            $label = $failed ? __('Unavailable') : ($position === null ? __('Not shown') : '#'.$position);
                            $tone = $failed ? 'border-gray-200 bg-gray-50 text-gray-500 dark:border-white/10 dark:bg-white/5'
                                : ($position === null ? 'border-danger-500 bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-300'
                                : ($position <= 3 ? 'border-success-500 bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-300'
                                : ($position <= 10 ? 'border-success-300 bg-success-100 text-success-800 dark:bg-success-500/10 dark:text-success-300'
                                : ($position <= 20 ? 'border-warning-500 bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-300'
                                : 'border-danger-500 bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-300'))));
                        @endphp
                        <div class="flex min-h-11 items-center justify-center rounded border p-1 text-center text-xs font-bold {{ $tone }}">{{ $label }}</div>
                    @endforeach
                </div>
            </x-greplio.section>
            </div>

            <x-greplio.section :title="__('Change over time')">
                @php $history = $this->history(); @endphp
                @if (count($history) < 2)
                    <p class="greplio-body">{{ __('This is the first measurement I can compare against. A later one with the same settings will show the change.') }}</p>
                @else
                    <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                        @foreach ($history as $row)
                            <li>{{ \Illuminate\Support\Carbon::parse($row['at'])->isoFormat('LL') }}: {{ __('top three at :top of :total points', ['top' => $row['top3'], 'total' => $row['points']]) }}</li>
                        @endforeach
                    </ul>
                @endif
            </x-greplio.section>

            <x-greplio.section :title="__('Who appears in the top three')">
                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @forelse (collect($scan['competitors'] ?? [])->where('top3', '>', 0) as $rival)
                        <li class="py-2">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $rival['name'] }}</p>
                            <p class="greplio-supporting">
                                {{ __('Top three at :count points', ['count' => (int) $rival['top3']]) }}
                                @if (($rival['rating'] ?? null) !== null) · {{ __(':rating stars', ['rating' => $rival['rating']]) }}@if (($rival['review_count'] ?? null) !== null), {{ __(':count reviews', ['count' => number_format((int) $rival['review_count'])]) }}@endif @endif
                            </p>
                        </li>
                    @empty
                        <li class="greplio-body">{{ __('No comparable business was observed for this search.') }}</li>
                    @endforelse
                </ul>
            </x-greplio.section>
        @endif
    </div>
</x-filament-panels::page>
