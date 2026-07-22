@php
    $badgeClasses = [
        'success' => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-300 dark:ring-emerald-400/30',
        'warning' => 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-400/30',
        'danger' => 'bg-rose-50 text-rose-700 ring-rose-600/20 dark:bg-rose-500/10 dark:text-rose-300 dark:ring-rose-400/30',
        'info' => 'bg-sky-50 text-sky-700 ring-sky-600/20 dark:bg-sky-500/10 dark:text-sky-300 dark:ring-sky-400/30',
        'gray' => 'bg-gray-50 text-gray-700 ring-gray-600/20 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10',
    ];

    $copyScript = <<<'JS'
        async function greplioCopyFromVisibleElement(id, statusId) {
            const element = document.getElementById(id);
            const status = document.getElementById(statusId);

            if (! element) {
                return;
            }

            const text = element.value || element.innerText || '';

            try {
                if (! navigator.clipboard) {
                    throw new Error('clipboard unavailable');
                }

                await navigator.clipboard.writeText(text);

                if (status) {
                    status.innerText = 'Copied';
                    status.className = 'text-xs font-medium text-emerald-600 dark:text-emerald-400';
                }
            } catch (error) {
                if (typeof element.select === 'function') {
                    element.select();
                }

                try {
                    document.execCommand('copy');

                    if (status) {
                        status.innerText = 'Copied';
                        status.className = 'text-xs font-medium text-emerald-600 dark:text-emerald-400';
                    }
                } catch (fallbackError) {
                    if (status) {
                        status.innerText = 'Text selected. Press Ctrl+C / Cmd+C.';
                        status.className = 'text-xs font-medium text-amber-600 dark:text-amber-400';
                    }
                }
            }
        }
    JS;
@endphp

<div class="space-y-6" data-greplio-reportability-details>
    <script>
        {!! $copyScript !!}
    </script>

    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Review') }}</h3>
        <div class="overflow-hidden rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
            <table class="w-full table-fixed divide-y divide-gray-950/10 text-sm dark:divide-white/10">
                <tbody class="divide-y divide-gray-950/10 dark:divide-white/10">
                    @foreach ($reviewSummaryRows as $row)
                        <tr>
                            <th class="w-48 bg-gray-50 px-3 py-2 text-left font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ $row['label'] }}</th>
                            <td class="px-3 py-2 text-gray-950 dark:text-gray-100">{{ $row['value'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

   <section class="space-y-2">
       <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Google policy analysis') }}</h3>
       <div class="overflow-hidden rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
           <table class="w-full table-fixed divide-y divide-gray-950/10 text-sm dark:divide-white/10">
               <tbody class="divide-y divide-gray-950/10 dark:divide-white/10">
                   @foreach ($recommendationRows as $row)
                       <tr>
                           <th class="w-56 bg-gray-50 px-3 py-2 text-left font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ $row['label'] }}</th>
                           <td class="px-3 py-2 text-gray-950 dark:text-gray-100">
                               @if (isset($row['badge']))
                                   <span class="inline-flex rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset {{ $badgeClasses[$row['badge']] ?? $badgeClasses['gray'] }}">{{ $row['value'] }}</span>
                               @else
                                   {{ $row['value'] }}
                               @endif
                           </td>
                       </tr>
                   @endforeach
               </tbody>
           </table>
       </div>
   </section>

    @php
        $whyNot = $record->whyNotReportable();
        $verdict = $record->reportabilityVerdict();
    @endphp
    @if (in_array($verdict, ['not_reportable', 'insufficient_evidence', 'longshot']) && isset($whyNot['why_not_reportable']))
    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Why this review is not a strong report candidate') }}</h3>
        <div class="overflow-hidden rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
            <table class="w-full table-fixed divide-y divide-gray-950/10 text-sm dark:divide-white/10">
                <tbody class="divide-y divide-gray-950/10 dark:divide-white/10">
                    <tr>
                        <th class="w-48 bg-gray-50 px-3 py-2 text-left font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ __('Why not reportable') }}</th>
                        <td class="px-3 py-2 text-gray-950 dark:text-gray-100">{{ $whyNot['why_not_reportable'] }}</td>
                    </tr>
                    <tr>
                        <th class="w-48 bg-gray-50 px-3 py-2 text-left font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ __('Suggested reply angle') }}</th>
                        <td class="px-3 py-2 text-gray-950 dark:text-gray-100">{{ $whyNot['suggested_public_reply_angle'] }}</td>
                    </tr>
                    <tr>
                        <th class="w-48 bg-gray-50 px-3 py-2 text-left font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ __('Avoid reporting because') }}</th>
                        <td class="px-3 py-2 text-gray-950 dark:text-gray-100">{{ $whyNot['avoid_reporting_because'] }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
    @endif

    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Evidence') }}</h3>
        <div class="overflow-x-auto rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
            <table class="min-w-full divide-y divide-gray-950/10 text-sm dark:divide-white/10">
                <thead class="bg-gray-50 dark:bg-white/5">
                    <tr>
                        <th class="px-3 py-2 text-left font-medium text-gray-700 dark:text-gray-300">{{ __('Google report category') }}</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-700 dark:text-gray-300">{{ __('Evidence snippet') }}</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-700 dark:text-gray-300">{{ __('Why it matters') }}</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-700 dark:text-gray-300">{{ __('Missing evidence / what to verify') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-950/10 dark:divide-white/10">
                    @foreach ($evidenceRows as $row)
                        <tr>
                            <td class="px-3 py-2 align-top text-gray-950 dark:text-gray-100">{{ $row['category'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-700 dark:text-gray-300">{{ $row['snippet'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-700 dark:text-gray-300">{{ $row['why'] }}</td>
                            <td class="px-3 py-2 align-top text-gray-700 dark:text-gray-300">{{ $row['missing'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($record->canCopyReportNote())
        <section class="space-y-2">
            <div class="flex items-center justify-between gap-3">
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Suggested Manual Report Note') }}</h3>
                <div class="flex items-center gap-2">
                    <span id="{{ $reportNoteId }}-status" class="text-xs text-gray-500 dark:text-gray-400"></span>
                    <button type="button" class="rounded-md bg-gray-950 px-3 py-1.5 text-xs font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200" onclick="greplioCopyFromVisibleElement('{{ $reportNoteId }}', '{{ $reportNoteId }}-status')">{{ __('Copy') }}</button>
                </div>
            </div>
            <textarea id="{{ $reportNoteId }}" readonly class="min-h-32 w-full rounded-lg border-gray-300 bg-white text-sm text-gray-950 shadow-sm dark:border-white/10 dark:bg-gray-900 dark:text-gray-100">{{ $record->augmentedReportNote() ?? $record->suggested_report_note }}</textarea>
        </section>
    @endif

    @if ($record->canCopyReportNote())
    <section class="space-y-2">
        <div class="flex items-center justify-between gap-3">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Business workflow') }}</h3>
            <div class="flex items-center gap-2">
                <span id="{{ $manualStepsId }}-status" class="text-xs text-gray-500 dark:text-gray-400"></span>
                <button type="button" class="rounded-md bg-gray-950 px-3 py-1.5 text-xs font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200" onclick="greplioCopyFromVisibleElement('{{ $manualStepsId }}', '{{ $manualStepsId }}-status')">{{ __('Copy') }}</button>
            </div>
        </div>
        <ol id="{{ $manualStepsId }}" class="list-decimal space-y-1 rounded-lg bg-gray-50 px-8 py-4 text-sm text-gray-800 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10">
            @foreach ($manualSteps as $step)
                <li>{{ $step }}</li>
            @endforeach
        </ol>
    </section>
    @endif

    <section class="rounded-lg bg-sky-50 px-4 py-3 text-sm text-sky-900 ring-1 ring-sky-700/20 dark:bg-sky-500/10 dark:text-sky-100 dark:ring-sky-400/30">
        <h3 class="font-semibold">{{ __('Disclaimer') }}</h3>
        <p class="mt-1">{{ $record->disclaimer }}</p>
    </section>
</div>
