<x-filament-panels::page>
    @php
        $mine = $this->observation()['business'] ?? [];
        $changes = collect($this->check()['changes']['items'] ?? [])->where('kind', 'competitor');
        $gaps = $this->gaps();
        $hasRanking = collect($this->observation()['ranking'] ?? [])->contains(fn (array $scan): bool => \App\Services\ContinuousIntelligence\MeasurementState::isMeasured($scan));
    @endphp

    <div class="greplio-page">
        @include('filament.dashboard.location.partials.simulated')
        @livewire(\App\Livewire\LocationAnalysisStatus::class, ['locationId' => (int) $this->locationId], key('analysis-status'))

        @if ($this->competitors() === [])
            @include('filament.dashboard.location.partials.no-check')
        @else
            @if ($changes->isNotEmpty())
                <x-greplio.section :title="__('What changed')">
                    <ul class="list-inside list-disc text-sm text-gray-700 dark:text-gray-300">
                        @foreach ($changes as $change)<li>{{ $change['text'] }}</li>@endforeach
                    </ul>
                </x-greplio.section>
            @endif

            @if ($gaps !== [])
                <x-greplio.section :title="$hasRanking ? __('Where competitors are stronger') : __('Profile differences to investigate')">
                    <div class="divide-y divide-gray-100 dark:divide-gray-800">
                        @foreach ($gaps as $gap)
                            <div class="py-4 first:pt-0 last:pb-0">
                                <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $gap['title'] }}</p>
                                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $gap['summary'] }}</p>
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $gap['why_it_matters'] }}</p>
                                <p class="mt-2 text-sm text-gray-700 dark:text-gray-300">{{ $gap['recommended_improvement'] }}</p>
                                <x-filament::link :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl(['location' => $this->locationId]).(($gap['opportunity_id'] ?? null) ? '?opportunity='.(int) $gap['opportunity_id'] : '')" class="min-h-11">{{ __('Review this in Growth Opportunities') }}</x-filament::link>
                            </div>
                        @endforeach
                    </div>
                </x-greplio.section>
            @endif

            @if (($mine['rating'] ?? null) !== null)
                <p class="greplio-supporting">{{ __('You: :rating stars.', ['rating' => $mine['rating']]) }} @if (($mine['reviews'] ?? null) !== null){{ __(':count reviews.', ['count' => number_format((int) $mine['reviews'])]) }}@endif</p>
            @endif

            {{ $this->table }}

            <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl(['location' => $this->locationId])" icon="heroicon-o-arrow-right" class="min-h-11">{{ __('See what I recommend') }}</x-filament::button>
        @endif
    </div>
</x-filament-panels::page>
