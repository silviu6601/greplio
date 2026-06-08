@php
    $sampleCsvContent ??= '';
@endphp

<div class="space-y-4">
    <div class="rounded-lg border border-gray-200 p-4">
        <h3 class="text-sm font-semibold text-gray-950">{{ __('Add contacts') }}</h3>
        <p class="mt-1 text-sm text-gray-600">
            {{ __('Save this campaign as a draft, then upload a CSV or add contacts manually on the next screen. Only include contacts who gave permission to receive review requests.') }}
        </p>
    </div>

    <div class="grid gap-3 md:grid-cols-3">
        <a
            class="inline-flex items-center justify-center rounded-lg border border-primary-600 bg-primary-600 px-4 py-3 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-500"
            download="review-request-recipients-sample.csv"
            href="data:text/csv;charset=utf-8,{{ rawurlencode($sampleCsvContent) }}"
        >
            {{ __('Download Sample CSV') }}
        </a>

        <button
            class="inline-flex cursor-not-allowed items-center justify-center rounded-lg border border-gray-300 bg-gray-50 px-4 py-3 text-sm font-semibold text-gray-500"
            disabled
            type="button"
        >
            {{ __('Upload CSV after saving') }}
        </button>

        <button
            class="inline-flex cursor-not-allowed items-center justify-center rounded-lg border border-gray-300 bg-gray-50 px-4 py-3 text-sm font-semibold text-gray-500"
            disabled
            type="button"
        >
            {{ __('Add Contact Manually after saving') }}
        </button>
    </div>

    <p class="text-sm text-gray-600">
        {{ __('Click Save Draft & Add Contacts to continue to the campaign screen with working Upload CSV and Add Contact Manually actions.') }}
    </p>
</div>
