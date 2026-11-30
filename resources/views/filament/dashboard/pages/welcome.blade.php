<x-filament-panels::page>
    @php($locations = $this->locations())

    @if ($locations->isEmpty())
        <div class="flex min-h-[55vh] flex-col items-center justify-center px-4 py-10 text-center">
            <div class="mx-auto w-full max-w-lg">
                <div class="mx-auto mb-6 flex h-16 w-16 items-center justify-center rounded-2xl bg-primary-500/10 text-primary-600">
                    <x-filament::icon
                        icon="heroicon-o-map-pin"
                        class="h-8 w-8"
                        aria-hidden="true"
                    />
                </div>

                <h1 class="text-2xl font-bold tracking-tight text-gray-900 sm:text-3xl dark:text-gray-100">
                    {{ __('Welcome to Greplio') }}
                </h1>

                <p class="mt-3 text-sm leading-6 text-gray-600 sm:text-base dark:text-gray-300">
                    {{ __('Manage your Google reputation and local growth from one simple place.') }}
                </p>

                <p class="mt-2 text-sm leading-6 text-gray-500 dark:text-gray-400">
                    {{ __('Start by adding your first business location.') }}
                </p>

                <div class="mt-8">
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
            <x-slot name="description">{{ __('Every location is managed inside your workspace.') }}</x-slot>

            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($locations as $location)
                    <li class="flex items-center gap-3 py-3">
                        <x-filament::icon icon="heroicon-o-map-pin" class="h-5 w-5 text-primary-600" aria-hidden="true" />
                        <span class="text-sm font-medium text-gray-900 dark:text-white">{{ $location->name }}</span>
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
