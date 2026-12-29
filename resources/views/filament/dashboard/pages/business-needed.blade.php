<x-filament-panels::page>
    <x-greplio.section :title="__('Connect your business first')" :note="$this->explanation()">
        @if ($this->canCreateLocation())
            <p class="greplio-body">{{ __('There is nothing to show yet. It appears here once your Google Business Profile is connected.') }}</p>
            <x-filament::button tag="a" :href="\App\Filament\Dashboard\Pages\Dashboard::getUrl()" icon="heroicon-o-arrow-right" class="min-h-11 w-full sm:w-auto">
                {{ $this->setupStarted() ? __('Continue setup') : __('Connect your business') }}
            </x-filament::button>
        @else
            <p class="greplio-body">{{ __('No locations have been assigned to you yet. Please ask a workspace administrator for access.') }}</p>
        @endif
    </x-greplio.section>
</x-filament-panels::page>
