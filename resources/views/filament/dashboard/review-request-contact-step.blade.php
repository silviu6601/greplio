@php
    $sampleCsvContent ??= '';
@endphp

<div class="space-y-4">
    <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-800">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Add leads') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __('Create the request first, then import or add consented leads on the builder page.') }}
        </p>
    </div>

    <div class="grid gap-3 md:grid-cols-3">
        <a
            class="inline-flex items-center justify-center rounded-lg border border-gray-300 px-4 py-3 text-sm font-semibold text-gray-700 shadow-sm transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
            download="review-request-leads-sample.csv"
            href="data:text/csv;charset=utf-8,{{ rawurlencode($sampleCsvContent) }}"
        >
            {{ __('Download Sample CSV') }}
        </a>

        <button
            class="inline-flex cursor-not-allowed items-center justify-center rounded-lg border border-gray-300 bg-gray-50 px-4 py-3 text-sm font-semibold text-gray-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-500"
            disabled
            type="button"
        >
            {{ __('Import Leads after saving') }}
        </button>

        <button
            class="inline-flex cursor-not-allowed items-center justify-center rounded-lg border border-gray-300 bg-gray-50 px-4 py-3 text-sm font-semibold text-gray-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-500"
            disabled
            type="button"
        >
            {{ __('Add Lead after saving') }}
        </button>
    </div>

    <p class="text-sm text-gray-600 dark:text-gray-400">
        {{ __('Click Create Review Request to continue to the builder with import and add-lead actions.') }}
    </p>
</div>
