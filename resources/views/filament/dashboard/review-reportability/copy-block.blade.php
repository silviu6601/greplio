@php
    $statusId = $elementId.'-status';
@endphp

<div class="space-y-3">
    <script>
        async function greplioCopyReportabilityText(id, statusId) {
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
    </script>

    <div class="flex items-center justify-between gap-3">
        @if(filled($label ?? null))
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ $label }}</h3>
        @endif
        <div class="flex items-center gap-2">
            <span id="{{ $statusId }}" class="text-xs text-gray-500 dark:text-gray-400"></span>
            <button type="button" class="rounded-md bg-gray-950 px-3 py-1.5 text-xs font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200" onclick="greplioCopyReportabilityText('{{ $elementId }}', '{{ $statusId }}')">{{ __('Copy') }}</button>
        </div>
    </div>

    <textarea id="{{ $elementId }}" readonly class="min-h-40 w-full rounded-lg border-gray-300 bg-white text-sm text-gray-950 shadow-sm dark:border-white/10 dark:bg-gray-900 dark:text-gray-100">{{ $text }}</textarea>
</div>
