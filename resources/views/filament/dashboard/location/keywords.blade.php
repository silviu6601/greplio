<x-filament-panels::page>
    <div class="greplio-page">
        @livewire(\App\Livewire\LocationAnalysisStatus::class, ['locationId' => (int) $this->locationId], key('analysis-status'))
        @if ($this->groups() === [])
            @include('filament.dashboard.location.partials.no-check')
        @else
            {{ $this->table }}
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl(['location' => $this->locationId])" icon="heroicon-o-arrow-right" class="min-h-11">{{ __('See what I recommend') }}</x-filament::button>
        @endif
    </div>
</x-filament-panels::page>
