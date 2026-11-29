<div class="flex min-h-[65vh] flex-col items-center justify-center px-4 py-12 text-center">
    <div class="mx-auto w-full max-w-lg">
        <div class="mx-auto mb-6 flex h-16 w-16 items-center justify-center rounded-2xl bg-primary-500/10 text-primary-600">
            <x-filament::icon
                icon="heroicon-o-map-pin"
                class="h-8 w-8"
            />
        </div>

        <h1 class="text-2xl font-bold tracking-tight text-gray-900 sm:text-3xl dark:text-gray-100">
            {{ __('Welcome to Greplio') }}
        </h1>

        <p class="mt-3 text-sm leading-6 text-gray-600 sm:text-base dark:text-gray-300">
            {{ __('Greplio helps your business rank higher on Google and collect more genuine reviews.') }}
        </p>

        <p class="mt-2 text-sm leading-6 text-gray-500 dark:text-gray-400">
            {{ __('Start by adding your first business location.') }}
        </p>

        <div class="mt-8">
            <x-filament::button
                wire:click="mountAction('addFirstLocation')"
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
