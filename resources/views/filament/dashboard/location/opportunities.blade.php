<x-filament-panels::page>
    @php $location = $this->selectedLocation(); @endphp

    <div class="greplio-focused-flow">
        @if ($this->canManage($location))
            <div class="flex flex-wrap gap-3">
                <x-filament::button wire:click="runCycle" wire:loading.attr="disabled" icon="heroicon-o-arrow-path" class="min-h-11">{{ __('Check my opportunities now') }}</x-filament::button>
                @if ($this->hasIntelligence())
                    <x-filament::button color="gray" wire:click="togglePause" class="min-h-11" :icon="$this->monitoringPaused() ? 'heroicon-o-play' : 'heroicon-o-pause'">{{ $this->monitoringPaused() ? __('Resume checks') : __('Pause checks') }}</x-filament::button>
                @endif
            </div>
        @endif

        @if ($this->hasIntelligence())
            @include('filament.dashboard.pages.partials.growth-intelligence', ['location' => $location])
        @else
            <x-greplio.section :title="__('No opportunities yet')">
                <p class="greplio-body">{{ __('I need a first look at this business before I can recommend anything. That comes from its Business Growth Report.') }}</p>
                <x-filament::button tag="a" color="gray" :href="route('prospect-analysis.index')" icon="heroicon-o-chart-bar" class="min-h-11">{{ __('Get the report') }}</x-filament::button>
            </x-greplio.section>
        @endif
    </div>
</x-filament-panels::page>
