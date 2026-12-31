<x-filament-panels::page>
    @php $location = $this->selectedLocation(); @endphp

    <div class="greplio-page">
        @livewire(\App\Livewire\LocationAnalysisStatus::class, ['locationId' => (int) $this->locationId], key('analysis-status'))
        @php $recommendations = $this->recommendations(); @endphp
        @if ($this->opportunity !== null)
            @php $target = $this->growthOpportunities()->first(fn (array $row): bool => $row['model']->id === (int) $this->opportunity); @endphp
            @if ($target !== null)
                <x-greplio.section :title="__('The recommendation you asked about')">
                    <p class="greplio-supporting">{{ __('Opportunity') }} #{{ $target['model']->id }} · {{ $target['model']->opportunity_key }}</p>
                    <p class="font-semibold text-gray-950 dark:text-white">{{ $target['model']->title }}</p>
                    <p class="greplio-supporting">{{ $target['model']->summary }}</p>
                    <x-filament::button wire:click="openOpportunity({{ (int) $this->opportunity }})" icon="heroicon-o-eye" class="min-h-11">{{ __('Open details') }}</x-filament::button>
                    <div class="mt-4">
                        @include('filament.dashboard.pages.partials.opportunity-details', ['row' => $target, 'location' => $location, 'manage' => $this->canManage($location)])
                    </div>
                </x-greplio.section>
            @endif
        @endif
        <x-greplio.section :title="__('Your business profile')">
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @forelse ($recommendations as $row)
                    <li class="space-y-1 py-3" wire:key="recommendation-{{ $row['id'] }}">
                        <p class="font-semibold text-gray-950 dark:text-white">{{ $row['title'] }}</p>
                        <p class="greplio-supporting">{{ $row['why'] }}</p>
                        <p class="greplio-supporting">{{ $row['label'] }} · {{ __('Found :date', ['date' => $row['found_at']->isoFormat('LL')]) }}</p>
                        <div class="flex flex-wrap items-center gap-x-4">
                            <x-filament::link :href="$row['url']" class="min-h-11 content-center">{{ __('Open') }}</x-filament::link>
                            @if ($this->canManage($location))
                                <x-filament::link tag="button" color="gray" wire:click="decideRecommendation({{ $row['id'] }}, 'deferred')" class="min-h-11">{{ __('Later') }}</x-filament::link>
                                <x-filament::link tag="button" color="gray" wire:click="decideRecommendation({{ $row['id'] }}, 'rejected')" class="min-h-11">{{ __('Not for me') }}</x-filament::link>
                            @endif
                        </div>
                    </li>
                @empty
                    <li class="greplio-body py-2">{{ $this->emptyRecommendations() }}</li>
                @endforelse
            </ul>
        </x-greplio.section>

        @if ($this->canManage($location) && $this->hasIntelligence())
            <div class="flex flex-wrap gap-3">
                <x-filament::button wire:click="runCycle" wire:loading.attr="disabled" icon="heroicon-o-arrow-path" class="min-h-11">{{ __('Check my opportunities now') }}</x-filament::button>
                <x-filament::button color="gray" wire:click="togglePause" class="min-h-11" :icon="$this->monitoringPaused() ? 'heroicon-o-play' : 'heroicon-o-pause'">{{ $this->monitoringPaused() ? __('Resume checks') : __('Pause checks') }}</x-filament::button>
            </div>
        @endif

        @if ($this->hasIntelligence())
            @include('filament.dashboard.pages.partials.growth-intelligence', ['location' => $location])
        @else
            {{-- A saved report with only the same name is used when the owner says it is theirs. --}}
            @php $reports = $this->canManage($location) ? $this->reports() : collect(); @endphp
            @if ($reports->isNotEmpty())
                <x-greplio.section :title="__('Is this your business?')">
                    <p class="greplio-body">{{ __('I found your Business Growth Report for this business. Use it and I will take my first look.') }}</p>
                    @foreach ($reports as $report)
                        <div class="space-y-2">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $report->business_name }}</p>
                            <p class="greplio-supporting">{{ $report->address }}</p>
                            <x-filament::button wire:click="useReport({{ $report->id }})" wire:loading.attr="disabled" icon="heroicon-o-check" class="min-h-11">{{ __('Yes, this is my business') }}</x-filament::button>
                        </div>
                    @endforeach
                </x-greplio.section>
            @endif
        @endif
    </div>
</x-filament-panels::page>
