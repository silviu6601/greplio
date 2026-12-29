{{-- Before the first analysis, the status notice above says what to do. --}}
@if ($this->analysisLinked())
    <x-greplio.section :title="__('Nothing has been measured for this business yet')">
        <p class="greplio-body">{{ __('I need a first look at this business. Start it on Growth Opportunities and I will show what customers search for and where you appear.') }}</p>
        <x-filament::button tag="a" :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl(['location' => $this->locationId])" icon="heroicon-o-arrow-right" class="min-h-11">{{ __('Go to Growth Opportunities') }}</x-filament::button>
    </x-greplio.section>
@endif
