<x-filament-panels::page>
    <div class="grid gap-4 lg:grid-cols-3">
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

        <a
            href="{{ $this->googleLiveChecksUrl() }}"
            class="block rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:border-primary-500 hover:shadow-md dark:border-gray-800 dark:bg-gray-900 dark:hover:border-primary-500"
        >
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google Live Checks') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('View recent live Google data checks and troubleshooting history.') }}
            </p>
        </a>

        <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google Review Policy Cache') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('Status: :status. Last checked: :checked.', [
                    'status' => $this->googlePolicySnapshot()['policy_source_status'],
                    'checked' => $this->googlePolicySnapshot()['policy_last_checked_at'] ?? __('fallback pack'),
                ]) }}
            </p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {{ trans_choice(':count category-pack change logged|:count category-pack changes logged', count($this->googlePolicyChangeLog()), ['count' => count($this->googlePolicyChangeLog())]) }}
            </p>
        </section>
    </div>
</x-filament-panels::page>
