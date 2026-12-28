<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $cards = $this->cards();
        $profile = $this->profile();
        $media = $this instanceof \App\Filament\Dashboard\Pages\Location\PhotosMedia ? collect($profile['media_items'] ?? []) : collect();
    @endphp

    <div class="greplio-focused-flow">
        @if ($profile === [])
            <x-greplio.section :title="__('I have not read this profile from Google yet')">
                <p class="greplio-body">
                    {{ $location->google_connection_status === 'connected'
                        ? __('Your connection is saved. Read your profile to see what Google shows today.')
                        : __('Connect this business to Google and I will show what customers see and what to improve.') }}
                </p>
                @if ($this->canManageLocation($location) && $location->google_connection_status === 'connected')
                    <x-filament::button wire:click="checkGoogle" wire:loading.attr="disabled" icon="heroicon-o-arrow-path" class="min-h-11">{{ __('Read my Google profile') }}</x-filament::button>
                @else
                    <x-filament::button tag="a" :href="\App\Filament\Dashboard\Pages\Dashboard::getUrl()" icon="heroicon-o-link" class="min-h-11">{{ __('Connect Google') }}</x-filament::button>
                @endif
            </x-greplio.section>
        @else
            @if ($media->isNotEmpty())
                <x-greplio.section :title="__('On Google now')">
                    <ul class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                        @foreach ($media->take(24) as $item)
                            @php $src = $item['thumbnailUrl'] ?? $item['googleUrl'] ?? null; @endphp
                            @if (is_string($src) && str_starts_with($src, 'https://'))
                                <li><img src="{{ $src }}" alt="{{ __('Business photo :number', ['number' => $loop->iteration]) }}" loading="lazy" class="aspect-square w-full rounded-lg object-cover"></li>
                            @endif
                        @endforeach
                    </ul>
                </x-greplio.section>
            @endif
            @include('filament.dashboard.pages.partials.profile-cards')
        @endif
    </div>
</x-filament-panels::page>
