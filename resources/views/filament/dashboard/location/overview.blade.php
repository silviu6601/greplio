<x-filament-panels::page>
    @php
        $score = $this->score();
        $opportunities = $this->opportunities();
        $waiting = $this->waiting();
        $done = $this->done();
        $checked = $this->lastChecked();
        $changes = collect($this->check()['changes']['items'] ?? [])->take(5);
        $id = ['location' => $this->locationId];
        $shortcuts = [
            [__('Keyword research'), \App\Filament\Dashboard\Pages\Location\KeywordResearch::getUrl($id)],
            [__('Competitor intelligence'), \App\Filament\Dashboard\Pages\Location\Competitors::getUrl($id)],
            [__('Improve my profile'), \App\Filament\Dashboard\Pages\Location\BusinessProfile::getUrl($id)],
            [__('Performance'), \App\Filament\Dashboard\Pages\Location\Performance::getUrl($id)],
        ];
    @endphp

    <div class="greplio-page">
        @php($progress = $this->progress())
        @if ($progress)
            @include('filament.dashboard.location.partials.progress')
        @else
            @include('filament.dashboard.location.partials.connected')
        @endif
        @include('filament.dashboard.location.partials.simulated')
        @livewire(\App\Livewire\LocationAnalysisStatus::class, ['locationId' => (int) $this->locationId], key('analysis-status'))

        <x-greplio.section :title="__('What needs your attention')">
                <ul class="space-y-1">
                    @forelse ($waiting as $item)
                        <li class="flex min-h-11 items-center"><x-filament::link :href="$item['url']" class="min-h-11">{{ $item['text'] }}</x-filament::link></li>
                    @empty
                        <li class="greplio-body">{{ __('Nothing needs your decision right now.') }}</li>
                    @endforelse
                </ul>
        </x-greplio.section>

        <x-greplio.section :title="__('Where you can attract more customers')">
                @php($found = $this->recommendations()->count())
                @if ($found > 0)
                    <p class="greplio-supporting">{{ trans_choice("I've looked at your profile and found :count way to improve it. Check anything I have wrong.|I've looked at your profile and found :count ways to improve it. Check anything I have wrong.", $found) }}</p>
                @endif
                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @forelse ($opportunities as $row)
                        <li class="py-2">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $row['title'] }}</p>
                            <p class="greplio-supporting">{{ $row['why'] }}</p>
                        </li>
                    @empty
                        <li class="greplio-body">{{ $this->hasOpportunityCheck() ? __('My last check found nothing new to recommend.') : __('I need a first look at this business before I can recommend anything.') }}</li>
                    @endforelse
                </ul>
                <x-filament::button tag="a" :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl($id)" icon="heroicon-o-arrow-right" class="min-h-11">{{ __('See all opportunities') }}</x-filament::button>
        </x-greplio.section>

        <x-greplio.section :title="__('How it is going')">
            <div class="greplio-list">
                <div class="space-y-2">
                    <h3 class="greplio-item-title">{{ __('What I am doing for you') }}</h3>
                <ul class="space-y-1">
                    @forelse ($this->progressLines() as $line)<li class="greplio-body">{{ $line }}</li>@empty<li class="greplio-body">{{ __('I have not reviewed this business yet.') }}</li>@endforelse
                </ul>
                @if ($checked)
                    <p class="greplio-supporting">{{ __('I last checked this business on :date.', ['date' => $checked]) }}</p>
                @endif
                <p class="greplio-supporting">{{ $this->hasOpportunityCheck() ? __('Local search and competitor research is running too.') : __('Local search and competitor research is a separate check that has not started yet.') }}</p>
                <x-filament::link :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl($id)" class="min-h-11">{{ $this->hasOpportunityCheck() ? __('See what I checked') : __('Set up opportunity checks') }}</x-filament::link>
                </div>
                <div class="space-y-2">
                    <h3 class="greplio-item-title">{{ __('Work completed') }}</h3>
                <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                    @forelse ($done as $line)<li>{{ $line }}</li>@empty<li>{{ __('No completed work to show yet.') }}</li>@endforelse
                </ul>
                </div>
                <div class="space-y-2">
                    <h3 class="greplio-item-title">{{ __('Is your business more visible?') }}</h3>
                @if ($score)
                    <p class="text-3xl font-bold text-gray-950 dark:text-white">{{ $score['value'] }}<span class="text-base text-gray-500 dark:text-gray-400">/100</span></p>
                    <p class="greplio-supporting">{{ $score['at'] ? __('Profile score from what the public can see, measured :date.', ['date' => \Illuminate\Support\Carbon::parse($score['at'])->isoFormat('LL')]) : __('Profile score from what the public can see.') }}</p>
                @endif
                @if ($changes->isNotEmpty())
                    <ul class="list-inside list-disc text-sm text-gray-700 dark:text-gray-300">
                        @foreach ($changes as $change)<li>{{ $change['text'] }}</li>@endforeach
                    </ul>
                @else
                    <p class="greplio-body">{{ __('There is no measured change to report yet.') }}</p>
                @endif
                <x-filament::link :href="\App\Filament\Dashboard\Pages\Location\Performance::getUrl($id)" class="min-h-11">{{ __('Calls, clicks and directions') }}</x-filament::link>
                </div>
            </div>
        </x-greplio.section>

        <nav aria-label="{{ __('Shortcuts') }}" class="flex flex-col sm:flex-row sm:flex-wrap sm:gap-x-6">
            @foreach ($shortcuts as [$label, $url])
                <x-filament::link :href="$url" class="min-h-11 content-center">{{ $label }}</x-filament::link>
            @endforeach
        </nav>
    </div>
</x-filament-panels::page>
