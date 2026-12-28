<x-filament-panels::page>
    @php
        $groups = $this->groups();
        $titles = [
            'weak' => [__('Where you can be seen more'), __('Customers search this and you are often outside the top three on the map.')],
            'confirm' => [__('Tell me first'), __('I will only work on these once you confirm you offer them.')],
            'strong' => [__('Where you already show well'), __('I keep watching these.')],
            'unmeasured' => [__('Map position not checked yet'), __('I have not checked where you appear for these. Missing figures are shown as not measured.')],
            'discovered' => [__('Newly found'), __('Ideas I am not yet sure about.')],
            'excluded' => [__('Left out'), __('Searches that do not fit your business.')],
        ];
    @endphp

    <div class="greplio-focused-flow">
        @if ($groups === [])
            @include('filament.dashboard.location.partials.no-check')
        @else
            @foreach ($titles as $key => [$title, $note])
                @if (! empty($groups[$key]))
                    <x-greplio.section :title="$title" :note="$note">
                        <ul class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($groups[$key] as $row)
                                <li class="space-y-1 py-3">
                                    <p class="break-words font-semibold text-gray-950 dark:text-white">{{ $row['keyword'] }}</p>
                                    <p class="greplio-supporting">
                                        {{ $row['volume'] === null ? __('Searches per month: not measured') : __(':count searches per month', ['count' => number_format((int) $row['volume'])]) }}
                                        @if ($row['trend'] === 'rising') · {{ __('rising') }} @elseif ($row['trend'] === 'falling') · {{ __('falling') }} @endif
                                        @if ($row['mapped'] && $row['points']) · {{ __('Top three at :top of :total map points', ['top' => (int) $row['top3'], 'total' => $row['points']]) }} @endif
                                    </p>
                                    @if ($row['reason'] ?? null)<p class="greplio-supporting">{{ __($row['reason']) }}</p>@endif
                                    @if ($row['mapped'])
                                        <x-filament::link :href="\App\Filament\Dashboard\Pages\Location\MapRankings::getUrl(['location' => $this->locationId, 'keyword' => $row['keyword']])">{{ __('See the map') }}</x-filament::link>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        @if (in_array($key, ['weak', 'confirm'], true))
                            <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\Location\GrowthOpportunities::getUrl(['location' => $this->locationId])" icon="heroicon-o-arrow-right" class="min-h-11">{{ __('See what I recommend') }}</x-filament::button>
                        @endif
                    </x-greplio.section>
                @endif
            @endforeach
        @endif
    </div>
</x-filament-panels::page>
