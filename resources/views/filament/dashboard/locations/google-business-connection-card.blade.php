<div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0 flex-1 space-y-3">
            <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ $title }}</h2>
            <p class="text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $body }}</p>

            <dl class="grid gap-3 sm:grid-cols-3">
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Google Business') }}</dt>
                    <dd class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">{{ $chips['google_business'] }}</dd>
                </div>
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Posting') }}</dt>
                    <dd class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">{{ $chips['posting'] }}</dd>
                </div>
                <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                    <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Review replies') }}</dt>
                    <dd class="mt-1 text-sm font-semibold text-gray-950 dark:text-white">{{ $chips['review_replies'] }}</dd>
                </div>
            </dl>
        </div>

        <a
            href="{{ $ctaUrl }}"
            class="{{ $connected ? 'inline-flex items-center justify-center rounded-md border border-gray-200 bg-white px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700' : 'inline-flex items-center justify-center rounded-md bg-teal-700 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400' }}"
        >
            {{ $ctaLabel }}
        </a>
    </div>

    @if (! $connected)
        <p class="mt-4 text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Each location must be connected separately.') }}</p>
    @endif
</div>
