<x-filament-panels::page>
    <div class="mx-auto w-full max-w-xl">
        <x-filament::section>
            <form wire:submit="submit" class="space-y-6">
                <div>
                    <label for="location-name" class="text-sm font-medium text-gray-950 dark:text-white">
                        {{ __('What should I call this location?') }}
                    </label>
                    <x-filament::input.wrapper class="mt-2">
                        <x-filament::input
                            id="location-name"
                            type="text"
                            wire:model="name"
                            placeholder="{{ __('e.g. Main Street') }}"
                            autocomplete="organization"
                            autofocus
                        />
                    </x-filament::input.wrapper>
                    @error('name')
                        <p class="mt-2 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('I will use this name in your updates and reports.') }}
                    </p>
                </div>

                <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                    <x-filament::button tag="a" color="gray" :href="$this->dashboardUrl()">
                        {{ __('Not now') }}
                    </x-filament::button>
                    <x-filament::button type="submit">
                        {{ __('Continue') }}
                    </x-filament::button>
                </div>
            </form>
        </x-filament::section>
    </div>
</x-filament-panels::page>
