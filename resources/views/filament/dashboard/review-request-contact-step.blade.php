@php
    $sampleCsvContent ??= '';
@endphp

<div class="space-y-4">
    <div class="grid gap-3 md:grid-cols-3">
        <div class="rounded-md border border-gray-200 bg-green-50 p-3 dark:border-gray-700 dark:bg-green-500/10">
            <div class="text-sm font-semibold text-green-800 dark:text-green-200">{{ __('1. Create campaign') }}</div>
            <p class="mt-1 text-xs text-green-700 dark:text-green-300">{{ __('Fill in the details above and save.') }}</p>
        </div>
        <div class="rounded-md border border-gray-200 bg-gray-50 p-3 dark:border-gray-800 dark:bg-gray-950">
            <div class="text-sm font-semibold text-gray-600 dark:text-gray-400">{{ __('2. Add leads') }}</div>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-500">{{ __('Import a CSV or add leads manually after saving.') }}</p>
        </div>
        <div class="rounded-md border border-gray-200 bg-gray-50 p-3 dark:border-gray-800 dark:bg-gray-950">
            <div class="text-sm font-semibold text-gray-600 dark:text-gray-400">{{ __('3. Review and send') }}</div>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-500">{{ __('Preview, check readiness, then send or schedule.') }}</p>
        </div>
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">
        {{ __('Required CSV columns: first_name, last_name, email, phone, email_consent, sms_consent, channel_preference, consent_source, consented_at, consent_note') }}
    </p>
</div>
