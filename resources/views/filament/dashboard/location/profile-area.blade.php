<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $cards = $this->cards();
        $profile = $this->profile();
        $media = $this instanceof \App\Filament\Dashboard\Pages\Location\PhotosMedia ? collect($profile['media_items'] ?? []) : collect();
    @endphp

    <div class="greplio-page">
        @php
            $read = $this->lastSuccessfulProfileRead();
            $retry = $this->canManageLocation($location) && filled($location->bundle_team_id) && filled($location->google_location_id);
        @endphp

        @if ($profile !== [] && ($this->profileReadFailed() || $this->profileReadStale() || $location->google_connection_status !== 'connected'))
            <div class="greplio-card border-warning-500 p-3 text-sm text-gray-800 dark:text-gray-200" role="status">
                <p class="font-semibold">{{ __('This may not be what Google shows today.') }}</p>
                <p>{{ $read ? __('I last read this profile on :date.', ['date' => $read->captured_at?->isoFormat('LL')]) : __('I could not read this profile recently.') }}</p>
            </div>
        @elseif ($profile !== [] && $read)
            <p class="greplio-supporting">{{ __('Read from Google on :date.', ['date' => $read->captured_at?->isoFormat('LL')]) }}</p>
        @endif

        @if ($profile === [])
            <x-greplio.section :title="__('I have not read this profile from Google yet')">
                <p class="greplio-body">
                    {{ $location->google_connection_status === 'connected'
                        ? __('Your connection is saved. Read your profile to see what Google shows today.')
                        : __('Connect this business to Google and I will show what customers see and what to improve.') }}
                </p>
                @if ($retry)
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
            @if ($this instanceof \App\Filament\Dashboard\Pages\Location\Services)
                @livewire(\App\Livewire\ServiceInventory::class, ['locationId' => (int) $location->id], key('service-inventory'))
            @endif
            @if ($this instanceof \App\Filament\Dashboard\Pages\Location\Categories && $this->categoryQuestions()->isNotEmpty())
                <x-greplio.section :title="__('Suggested categories')">
                    <ul class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($this->categoryQuestions() as $question)
                            <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-3">
                                <div class="min-w-0">
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ $question->offering }}</p>
                                    <p class="greplio-supporting">{{ $question->summary }}</p>
                                </div>
                                @if ($this->canManageLocation($location))
                                    <div class="flex flex-wrap gap-2">
                                        <x-filament::button size="sm" color="success" wire:click="confirmCategory({{ $question->id }})">{{ __('Confirm') }}</x-filament::button>
                                        <x-filament::button size="sm" color="gray" wire:click="declineCategory({{ $question->id }})">{{ __('Decline') }}</x-filament::button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </x-greplio.section>
            @endif
            @php $tabled = $this instanceof \Filament\Tables\Contracts\HasTable; @endphp
            @if ($tabled && ! $this instanceof \App\Filament\Dashboard\Pages\Location\Services)
                {{ $this->table }}
            @endif
            @if (! $this instanceof \App\Filament\Dashboard\Pages\Location\Services)
                @include('filament.dashboard.pages.partials.profile-cards', ['tabled' => $tabled])
            @endif
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\ProfileOptimization::getUrl(['location' => $location->id])" icon="heroicon-o-clipboard-document-check" class="min-h-11">{{ __('Full profile review and history') }}</x-filament::button>
        @endif
    </div>
</x-filament-panels::page>
