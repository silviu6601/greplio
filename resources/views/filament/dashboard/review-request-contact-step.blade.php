@php
    $sampleCsvContent ??= '';
@endphp

<div class="space-y-4">
    <div class="rounded-lg border border-gray-200 bg-gray-50 p-5 dark:border-gray-800 dark:bg-gray-950">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Next: add leads') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __('Save this campaign first, then import or add consented leads on the campaign builder.') }}
        </p>
        <div class="mt-3 flex flex-wrap items-center gap-3">
            <button
                class="inline-flex items-center justify-center rounded-md bg-primary-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-primary-500"
                type="submit"
            >
                {{ __('Create campaign and add leads') }}
            </button>
            <a
                class="inline-flex items-center justify-center rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
                download="review-request-leads-sample.csv"
                href="data:text/csv;charset=utf-8,{{ rawurlencode($sampleCsvContent) }}"
            >
                {{ __('Download Sample CSV') }}
            </a>
        </div>
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">
        {{ __('Required CSV columns: first_name, last_name, email, phone, email_consent, sms_consent, channel_preference, consent_source, consented_at, consent_note') }}
    </p>
</div>
