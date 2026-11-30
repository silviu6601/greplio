<x-filament-panels::page>
    @php($locations = $this->locations())

    @if ($locations->isEmpty())
        <div class="greplio-onboarding-page">
            <div class="greplio-onboarding-card">
                <div class="greplio-hero-icon">
                    <x-filament::icon
                        icon="heroicon-o-map-pin"
                        class="h-8 w-8 sm:h-10 sm:w-10"
                        aria-hidden="true"
                    />
                </div>

                <h1 class="greplio-display-title">
                    {{ __('Welcome to Greplio!') }}
                </h1>

                <p class="greplio-lead">
                    {{ __("I'm your AI growth manager for Google Business Profile.") }}
                </p>

                <p class="greplio-body mx-auto mt-3 max-w-xl">
                    {{ __("I'll help you rank higher on Google, get more genuine reviews and grow your business while you focus on what you do best.") }}
                </p>

                <div class="mt-8 sm:mt-10">
                    <x-filament::button
                        wire:click="addFirstLocation"
                        color="primary"
                        size="lg"
                        icon="heroicon-o-plus"
                        class="min-h-11 w-full sm:w-auto"
                    >
                        {{ __('Add your first location') }}
                    </x-filament::button>
                </div>
            </div>
        </div>
    @else
        <h1 class="greplio-page-title">{{ __('Your locations') }}</h1>

        <x-filament::section>
            <x-slot name="heading">{{ __('Locations I manage') }}</x-slot>
            <x-slot name="description">{{ __("Here are the locations I'm managing for you.") }}</x-slot>

            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($locations as $location)
                    <li class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex items-center gap-3">
                            <x-filament::icon icon="heroicon-o-map-pin" class="h-5 w-5 text-primary-600" aria-hidden="true" />
                            <span class="text-sm font-medium text-gray-900 dark:text-white">{{ $location->name }}</span>
                            <x-filament::badge :color="$location->isGoogleConnected() ? 'success' : 'gray'">
                                {{ $location->isGoogleConnected() ? __('Connected') : __('Not connected yet') }}
                            </x-filament::badge>
                        </div>
                        @unless ($location->isGoogleConnected())
                            <x-filament::button
                                tag="a"
                                color="gray"
                                class="min-h-11"
                                :href="\App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness::getUrl(['location' => $location->getKey()], true, 'dashboard', filament()->getTenant())"
                            >
                                {{ __('Connect Google Business Profile') }}
                            </x-filament::button>
                        @endunless
                    </li>
                @endforeach
            </ul>

            <div class="mt-6">
                <x-filament::button
                    wire:click="addFirstLocation"
                    color="primary"
                    icon="heroicon-o-plus"
                    class="min-h-11 w-full sm:w-auto"
                >
                    {{ __('Add another location') }}
                </x-filament::button>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
