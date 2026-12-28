<x-filament-panels::page>
    @php
        $periods = $this->periods();
        $searches = $this->searches();
    @endphp

    <div class="greplio-focused-flow">
        <x-greplio.section :title="__('Customer actions')">
            @if ($periods === [])
                <p class="greplio-body">{{ $this->location()->google_connection_status === 'connected'
                    ? __('Google has not given me calls, website clicks or directions for this business yet. I will show them as soon as they arrive.')
                    : __('Connect this business to Google to see calls, website clicks and directions.') }}</p>
            @else
                @if ($periods[0]['start'] && $periods[0]['end'])<p class="greplio-supporting">{{ __(':from to :to', ['from' => \Illuminate\Support\Carbon::parse($periods[0]['start'])->isoFormat('LL'), 'to' => \Illuminate\Support\Carbon::parse($periods[0]['end'])->isoFormat('LL')]) }}</p>@endif
                <dl class="grid grid-cols-2 gap-3">
                    @foreach (\App\Filament\Dashboard\Pages\Location\Performance::FIGURES as $key => $label)
                        <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                            <dt class="greplio-supporting">{{ __($label) }}</dt>
                            <dd class="text-2xl font-bold text-gray-950 dark:text-white">{{ isset($periods[0][$key]) ? number_format((int) $periods[0][$key]) : __('Not reported') }}</dd>
                            @if (isset($periods[0][$key], $periods[1][$key]))
                                <dd class="greplio-supporting">{{ __('Previous reading: :value', ['value' => number_format((int) $periods[1][$key])]) }}{{ $periods[1]['end'] ? ' ('.__('to :date', ['date' => \Illuminate\Support\Carbon::parse($periods[1]['end'])->isoFormat('LL')]).')' : '' }}</dd>
                            @endif
                        </div>
                    @endforeach
                </dl>
            @endif
        </x-greplio.section>

        @if ($searches !== [])
            <x-greplio.section :title="__('Searches Google says led to you')">
                <ul class="divide-y divide-gray-200 text-sm text-gray-700 dark:divide-white/10 dark:text-gray-300">
                    @foreach ($searches as $search)
                        <li class="flex justify-between gap-3 py-2">
                            <span class="break-words">{{ $search['searchKeyword'] ?? '' }}</span>
                            <span>{{ isset($search['insightsValue']['value']) ? number_format((int) $search['insightsValue']['value']) : __('Fewer than :count', ['count' => $search['insightsValue']['threshold'] ?? 15]) }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-greplio.section>
        @endif
    </div>
</x-filament-panels::page>
