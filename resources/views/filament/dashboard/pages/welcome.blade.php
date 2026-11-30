<x-filament-panels::page>
    @php($locations = $this->locations())

    @if ($locations->isEmpty())
        <div class="flex min-h-[60vh] flex-col items-center justify-center px-4 py-10 text-center sm:py-16 lg:py-24">
            <div class="mx-auto w-full max-w-2xl">
                <div class="mx-auto mb-6 flex h-16 w-16 items-center justify-center rounded-2xl bg-primary-50 text-primary-600 sm:mb-8 sm:h-20 sm:w-20 dark:bg-primary-500/10 dark:text-primary-400">
                    <x-filament::icon
                        icon="heroicon-o-map-pin"
                        class="h-8 w-8 sm:h-10 sm:w-10"
                        aria-hidden="true"
                    />
                </div>

                <h1 class="text-3xl font-bold tracking-tight text-gray-950 sm:text-4xl dark:text-white">
                    {{ __('Welcome to Greplio!') }}
                </h1>

                <p class="mx-auto mt-5 max-w-xl text-base font-medium leading-7 text-gray-900 sm:text-lg dark:text-gray-100">
                    {{ __("I'm your AI growth manager for Google Business Profile.") }}
                </p>

                <p class="mx-auto mt-3 max-w-xl text-sm leading-6 text-gray-600 sm:text-base sm:leading-7 dark:text-gray-300">
                    {{ __("I'll help you rank higher on Google, get more genuine reviews and grow your business while you focus on what you do best.") }}
                </p>

                <div class="mt-8 sm:mt-10">
                    <x-filament::button
                        wire:click="addFirstLocation"
                        color="primary"
                        size="lg"
                        icon="heroicon-o-plus"
                        class="w-full sm:w-auto"
                    >
                        {{ __('Add your first location') }}
                    </x-filament::button>
                </div>
            </div>
        </div>
    @else
        <x-filament::section>
            <x-slot name="heading">{{ __('Your locations') }}</x-slot>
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
                                size="sm"
                                color="gray"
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
                    class="w-full sm:w-auto"
                >
                    {{ __('Add another location') }}
                </x-filament::button>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
