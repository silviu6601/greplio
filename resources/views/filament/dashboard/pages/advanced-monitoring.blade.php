<x-filament-panels::page>
    <div class="grid gap-4 lg:grid-cols-2">
        <a
            href="{{ $this->reviewImportHistoryUrl() }}"
            class="block rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:border-primary-500 hover:shadow-md dark:border-gray-800 dark:bg-gray-900 dark:hover:border-primary-500"
        >
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Review Import History') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('See whether review imports completed and whether new reviews were found.') }}
            </p>
        </a>

        <a
            href="{{ $this->googleProfileDataUpdatesUrl() }}"
            class="block rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:border-primary-500 hover:shadow-md dark:border-gray-800 dark:bg-gray-900 dark:hover:border-primary-500"
        >
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google Profile Data Updates') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('See recent Google profile data imports and public profile changes.') }}
            </p>
        </a>
    </div>
</x-filament-panels::page>
