<x-filament-panels::page>
    <div class="greplio-page">
        @livewire(\App\Livewire\LocationAnalysisStatus::class, ['locationId' => (int) $this->locationId], key('analysis-status'))
        @if ($this->groups() === [])
            @include('filament.dashboard.location.partials.no-check')
        @else
            @php $market = $this->market(); @endphp
            @if ($market !== [])
                <x-greplio.section :title="__('Research market')" :note="__('Keyword ideas and search volumes use this market. Your dashboard language is separate.')">
                    <p class="greplio-body">
                        {{ collect([$market['locality'] ?? null, $market['country'] ?? null])->filter()->implode(', ') ?: __('Country not resolved') }}
                        · {{ strtoupper((string) ($market['language'] ?? '')) }}
                    </p>
                </x-greplio.section>
            @endif
            {{ $this->table }}
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl(['location' => $this->locationId])" icon="heroicon-o-arrow-right" class="min-h-11">{{ __('See what I recommend') }}</x-filament::button>
        @endif
    </div>
</x-filament-panels::page>
