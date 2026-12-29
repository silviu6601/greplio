<x-filament-panels::page>
    @php $location = $this->selectedLocation(); @endphp

    <div class="greplio-page">
        @livewire(\App\Livewire\LocationAnalysisStatus::class, ['locationId' => (int) $this->locationId], key('analysis-status'))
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
