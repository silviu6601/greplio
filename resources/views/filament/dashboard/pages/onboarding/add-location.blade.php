<x-filament-panels::page>
    <div class="greplio-form-card">
        <x-filament::section>
            <form wire:submit="submit" class="greplio-form-stack">
                <div>
                    <label for="location-name" class="greplio-field-label">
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
                        <p class="greplio-field-error">{{ $message }}</p>
                    @enderror
                    <p class="greplio-field-help">
                        {{ __('I will use this name in your updates and reports.') }}
                    </p>
                </div>

                <div class="greplio-form-actions">
                    <x-filament::button tag="a" color="gray" class="min-h-11" :href="$this->dashboardUrl()">
                        {{ __('Not now') }}
                    </x-filament::button>
                    <x-filament::button type="submit" class="min-h-11">
                        {{ __('Continue') }}
                    </x-filament::button>
                </div>
            </form>
        </x-filament::section>
    </div>
</x-filament-panels::page>
