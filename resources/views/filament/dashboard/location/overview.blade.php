<x-filament-panels::page>
    @php
        $score = $this->score();
        $opportunities = $this->opportunities();
        $waiting = $this->waiting();
        $done = $this->done();
        $changes = collect($this->check()['changes']['items'] ?? [])->take(5);
        $id = ['location' => $this->locationId];
    @endphp

    <div class="greplio-focused-flow">
        @include('filament.dashboard.location.partials.simulated')

        <x-greplio.section :title="__('Where you can attract more customers')">
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @forelse ($opportunities as $row)
                    <li class="py-2">
                        <p class="font-semibold text-gray-950 dark:text-white">{{ $row['title'] }}</p>
                        <p class="greplio-supporting">{{ $row['why'] }}</p>
                    </li>
                @empty
                    <li class="greplio-body">{{ $this->check() ? __('My last check found nothing new to recommend.') : __('I need a first look at this business before I can recommend anything.') }}</li>
                @endforelse
            </ul>
            <x-filament::button tag="a" :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl($id)" icon="heroicon-o-arrow-right" class="min-h-11">{{ __('See all opportunities') }}</x-filament::button>
        </x-greplio.section>

        <x-greplio.section :title="__('Waiting on you')">
            <ul class="space-y-1">
                @forelse ($waiting as $item)
                    <li class="min-h-11"><x-filament::link :href="$item['url']">{{ $item['text'] }}</x-filament::link></li>
                @empty
                    <li class="greplio-body">{{ __('Nothing needs your decision right now.') }}</li>
                @endforelse
            </ul>
        </x-greplio.section>

        @if ($score)
            <x-greplio.section :title="__('Profile score')" :note="$score['at'] ? __('From what the public can see, measured :date.', ['date' => \Illuminate\Support\Carbon::parse($score['at'])->isoFormat('LL')]) : __('From what the public can see.')">
                <p class="text-3xl font-bold text-gray-950 dark:text-white">{{ $score['value'] }}<span class="text-base text-gray-500">/100</span></p>
                <x-filament::link :href="\App\Filament\Dashboard\Pages\Location\BusinessProfile::getUrl($id)">{{ __('Improve my profile') }}</x-filament::link>
            </x-greplio.section>
        @endif

        <x-greplio.section :title="__('What I have been doing')">
            <ul class="list-inside list-disc text-sm text-gray-700 dark:text-gray-300">
                @forelse ($done as $line)<li>{{ $line }}</li>@empty<li>{{ __('I have not started work on this business yet.') }}</li>@endforelse
            </ul>
        </x-greplio.section>

        <x-greplio.section :title="__('Is business improving?')">
            @if ($changes->isNotEmpty())
                <ul class="list-inside list-disc text-sm text-gray-700 dark:text-gray-300">
                    @foreach ($changes as $change)<li>{{ $change['text'] }}</li>@endforeach
                </ul>
            @else
                <p class="greplio-body">{{ __('There is no measured change to report yet.') }}</p>
            @endif
            <x-filament::link :href="\App\Filament\Dashboard\Pages\Location\Performance::getUrl($id)">{{ __('Calls, clicks and directions') }}</x-filament::link>
        </x-greplio.section>
    </div>
</x-filament-panels::page>
