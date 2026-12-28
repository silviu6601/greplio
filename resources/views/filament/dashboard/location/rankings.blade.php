<x-filament-panels::page>
    @php $scan = $this->scan(); @endphp

    <div class="greplio-focused-flow">
        @if ($scan === null)
            @include('filament.dashboard.location.partials.no-check')
        @else
            <label class="block space-y-1">
                <span class="greplio-field-label">{{ __('Search') }}</span>
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="keyword" class="min-h-11">
                        @foreach ($this->keywords() as $option)
                            <option value="{{ $option }}" @selected($option === $scan['keyword'])>{{ $option }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>

            @php
                $rows = collect($scan['points'])->sortBy([['row', 'asc'], ['column', 'asc']])->groupBy('row');
                $columns = (int) ($scan['grid']['columns'] ?? 3);
                $radius = (float) ($scan['radius_meters'] ?? 0) / 1609.344;
            @endphp
            <x-greplio.section :title="__('Your position across the area')" :note="__('Each square is one place a customer could search from, arranged north to south, within about :miles miles of you. Measured :date.', ['miles' => number_format($radius, 1), 'date' => \Illuminate\Support\Carbon::parse($scan['observed_at'])->isoFormat('LL')])">
                <div class="grid gap-1" style="grid-template-columns: repeat({{ $columns }}, minmax(0, 1fr))">
                    @foreach ($rows->flatten(1) as $point)
                        @php
                            $failed = ($point['status'] ?? null) === 'provider_failure';
                            $position = $point['position'];
                            $label = $failed ? __('Unavailable') : ($position === null ? __('Not shown') : '#'.$position);
                            $tone = $failed ? 'border-gray-200 text-gray-500 dark:border-white/10'
                                : ($position !== null && $position <= 3 ? 'border-success-500 bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-300'
                                : 'border-warning-500 bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-300');
                        @endphp
                        <div class="flex min-h-11 items-center justify-center rounded border p-1 text-center text-xs font-bold {{ $tone }}">{{ $label }}</div>
                    @endforeach
                </div>
            </x-greplio.section>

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
