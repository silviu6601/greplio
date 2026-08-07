@php
use App\Models\LocationSeoEventOpportunity;
/** @var LocationSeoEventOpportunity $record */
/** @var string $draftText */
@endphp

<div class="space-y-4">
    <div>
        <p class="text-sm text-gray-500 mb-2">{{ __('Copy this text and paste into Google Business Profile manually. Greplio never publishes automatically.') }}</p>
    </div>

    <div class="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
        <pre class="whitespace-pre-wrap text-sm text-gray-800 dark:text-gray-200 font-sans">{{ $draftText }}</pre>
    </div>

    <button
        type="button"
        onclick="navigator.clipboard.writeText(this.parentElement.querySelector('pre').textContent)"
        class="inline-flex items-center gap-2 rounded-md bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-500"
    >
        <x-heroicon-o-clipboard-document class="h-4 w-4" />
        {{ __('Copy to clipboard') }}
    </button>
</div>
