<x-filament-panels::page>
    @php
        $summary = session('review_request_import_summary');
        $readiness = $this->readiness();
        $sampleCsvContent = $this->sampleCsvContent();
    @endphp

    <div class="space-y-6">
        @if (is_array($summary))
            <div class="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-900 dark:border-green-800 dark:bg-green-950 dark:text-green-100">
                <div class="font-semibold">
                    {{ __('Imported :imported leads. Skipped :skipped rows.', [
                        'imported' => $summary['imported_rows'] ?? 0,
                        'skipped' => $summary['skipped_rows'] ?? 0,
                    ]) }}
                </div>
                <div class="mt-1">
                    {{ __('Total rows: :total. Duplicates: :duplicates. Invalid: :invalid.', [
                        'total' => $summary['total_rows'] ?? 0,
                        'duplicates' => $summary['duplicate_rows'] ?? 0,
                        'invalid' => $summary['invalid_rows'] ?? 0,
                    ]) }}
                </div>
            </div>
        @endif

        <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                <div>
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Upload leads') }}</h2>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                        {{ __('Upload a CSV file or paste CSV content. Duplicates are skipped. Existing leads are reused and attached to this campaign.') }}
                    </p>
                </div>
                <a
                    class="inline-flex items-center justify-center rounded-lg border border-gray-300 px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
                    download="review-request-leads-sample.csv"
                    href="data:text/csv;charset=utf-8,{{ rawurlencode($sampleCsvContent) }}"
                >
                    {{ __('Download Sample CSV') }}
                </a>
            </div>

            <form action="{{ $this->importActionUrl() }}" class="mt-5 space-y-5" enctype="multipart/form-data" method="POST">
                @csrf

                <div>
                    <label class="block text-sm font-medium text-gray-950 dark:text-white" for="csv_file">
                        {{ __('CSV file') }}
                    </label>
                    <input
                        accept=".csv,.txt,text/csv,text/plain,application/vnd.ms-excel"
                        class="mt-2 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm file:mr-4 file:rounded-md file:border-0 file:bg-primary-600 file:px-3 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:bg-primary-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                        id="csv_file"
                        name="csv_file"
                        title="{{ __('Upload customers who gave permission to receive review requests.') }}"
                        type="file"
                    >
                    @error('csv_file')
                        <p class="mt-2 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror
                    <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Accepted: CSV or TXT, up to 5 MB. Only include customers who gave permission to receive review requests.') }}
                    </p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-950 dark:text-white" for="csv_content">
                        {{ __('Advanced: paste CSV content') }}
                    </label>
                    <textarea
                        class="mt-2 block min-h-52 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 font-mono text-sm text-gray-950 shadow-sm dark:border-gray-700 dark:bg-gray-950 dark:text-white"
                        id="csv_content"
                        name="csv_content"
                        placeholder="{{ __('Paste CSV rows here if file upload is restricted.') }}"
                    >{{ old('csv_content') }}</textarea>
                    @error('csv_content')
                        <p class="mt-2 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-gray-800 dark:bg-gray-950">
                    <div class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Expected headers') }}</div>
                    <pre class="mt-2 overflow-x-auto whitespace-pre-wrap text-xs text-gray-700 dark:text-gray-300">first_name,last_name,email,phone,email_consent,sms_consent,channel_preference,consent_source,consented_at,consent_note</pre>
                </div>

                <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 dark:border-amber-800 dark:bg-amber-950">
                    <label class="flex items-start gap-3 text-sm text-amber-900 dark:text-amber-100">
                        <input
                            class="mt-0.5 h-4 w-4 rounded border-amber-300 text-primary-600 focus:ring-primary-500"
                            name="attestation"
                            required
                            type="checkbox"
                            value="1"
                        >
                        <span>
                            {{ __('I confirm I have a legitimate right to contact these customers for honest feedback.') }}
                            <span class="block mt-1 text-xs text-amber-700 dark:text-amber-300">
                                {{ __('You are responsible for ensuring you have permission to contact these customers.') }}
                            </span>
                        </span>
                    </label>
                    @error('attestation')
                        <p class="mt-2 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <button
                        class="inline-flex items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-500"
                        type="submit"
                    >
                        {{ __('Import Leads') }}
                    </button>
                    <a
                        class="inline-flex items-center justify-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
                        href="{{ $this->builderUrl() }}"
                    >
                        {{ __('Back to Campaign Builder') }}
                    </a>
                </div>
            </form>
        </div>

        <div class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Readiness after import') }}</h2>
            @if ($readiness['is_ready'])
                <p class="mt-2 text-sm text-green-700 dark:text-green-300">
                    {{ __('Ready to send to :count selected leads.', ['count' => $readiness['selected_eligible_leads_count']]) }}
                </p>
            @else
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-300">
                    @foreach ($readiness['errors'] as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</x-filament-panels::page>
