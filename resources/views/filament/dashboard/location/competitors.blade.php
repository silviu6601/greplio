<x-filament-panels::page>
    @php
        $rivals = $this->competitors();
        $mine = $this->observation()['business'] ?? [];
        $changes = collect($this->check()['changes']['items'] ?? [])->where('kind', 'competitor');
    @endphp

    <div class="greplio-focused-flow">
        @include('filament.dashboard.location.partials.simulated')

        @if ($rivals === [])
            @include('filament.dashboard.location.partials.no-check')
        @else
            @if ($changes->isNotEmpty())
                <x-greplio.section :title="__('What changed')">
                    <ul class="list-inside list-disc text-sm text-gray-700 dark:text-gray-300">
                        @foreach ($changes as $change)<li>{{ $change['text'] }}</li>@endforeach
                    </ul>
                </x-greplio.section>
            @endif

            <x-greplio.section :title="__('Compared with you')" :note="($mine['rating'] ?? null) !== null ? __('You: :rating stars.', ['rating' => $mine['rating']]).(($mine['reviews'] ?? null) !== null ? ' '.__(':count reviews.', ['count' => number_format((int) $mine['reviews'])]) : '') : null">
                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($rivals as $rival)
                        <li class="space-y-1 py-3">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $rival['name'] }}</p>
                            <p class="greplio-supporting">
                                {{ ($rival['rating'] ?? null) !== null ? __(':rating stars', ['rating' => $rival['rating']]).(($rival['reviews'] ?? null) !== null ? ', '.__(':count reviews', ['count' => number_format((int) $rival['reviews'])]) : '') : __('Rating not observed') }}
                                @if (array_sum($rival['visibility'] ?? []) > 0) · {{ __('In the top three for :count of your searches', ['count' => count(array_filter($rival['visibility']))]) }} @endif
                            </p>
                            @foreach (['categories' => __('Categories'), 'services' => __('Services'), 'products' => __('Products')] as $field => $label)
                                @if (! empty($rival[$field]))
                                    <p class="break-words text-sm text-gray-700 dark:text-gray-300"><span class="font-semibold">{{ $label }}:</span> {{ implode(', ', array_slice($rival[$field], 0, 8)) }}</p>
                                @endif
                            @endforeach
                        </li>
                    @endforeach
                </ul>
                <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl(['location' => $this->locationId])" icon="heroicon-o-arrow-right" class="min-h-11">{{ __('See what I recommend') }}</x-filament::button>
            </x-greplio.section>
        @endif
    </div>
</x-filament-panels::page>
