<x-filament-panels::page>
    @php $location = $this->selectedLocation(); @endphp

    <div class="greplio-focused-flow">
        @if ($this->canManage($location) && $this->hasIntelligence())
            <div class="flex flex-wrap gap-3">
                <x-filament::button wire:click="runCycle" wire:loading.attr="disabled" icon="heroicon-o-arrow-path" class="min-h-11">{{ __('Check my opportunities now') }}</x-filament::button>
                <x-filament::button color="gray" wire:click="togglePause" class="min-h-11" :icon="$this->monitoringPaused() ? 'heroicon-o-play' : 'heroicon-o-pause'">{{ $this->monitoringPaused() ? __('Resume checks') : __('Pause checks') }}</x-filament::button>
            </div>
        @endif

        @if ($this->hasIntelligence())
            @include('filament.dashboard.pages.partials.growth-intelligence', ['location' => $location])
        @else
            @php $reports = $this->canManage($location) ? $this->reports() : collect(); @endphp
            <x-greplio.section :title="__('No opportunities yet')">
                @if ($reports->isNotEmpty())
                    <p class="greplio-body">{{ __('I found your Business Growth Report for this business. Use it and I will take my first look.') }}</p>
                    @foreach ($reports as $report)
                        <div class="space-y-2">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $report->business_name }}</p>
                            <p class="greplio-supporting">{{ $report->address }}</p>
                            <x-filament::button wire:click="useReport({{ $report->id }})" wire:loading.attr="disabled" icon="heroicon-o-check" class="min-h-11">{{ __('Yes, this is my business') }}</x-filament::button>
                        </div>
                    @endforeach
                @else
                    <p class="greplio-body">{{ __('I need a first look at this business before I can recommend anything. That comes from its Business Growth Report: get the report, save it to your account, then come back here.') }}</p>
                    <x-filament::button tag="a" color="gray" :href="route('prospect-analysis.index')" icon="heroicon-o-chart-bar" class="min-h-11">{{ __('Get the report') }}</x-filament::button>
                @endif
            </x-greplio.section>
        @endif
    </div>
</x-filament-panels::page>
