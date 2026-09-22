{{--
    Step 32B — the customer-facing message preview.

    The normal builder shows this instead of the template/subject/body form, so
    no raw review URL and no merge-tag syntax appear in the normal flow. The
    same partial renders inside the single Preview action.
--}}
@php
    $subject ??= null;
    $bodyHtml ??= null;
    $isSms ??= false;
    $locationName ??= '';
@endphp

<div class="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
    @if (! $isSms && filled($subject))
        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Subject') }}</p>
        <p class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ $subject }}</p>
    @endif

    <div class="mt-3">
        {{ $bodyHtml ?? new \Illuminate\Support\HtmlString('<span class="text-sm text-gray-500">'.e(__('Greplio is preparing this message.')).'</span>') }}
    </div>

    <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
        {{ __('Greplio replaces the customer name and review link for every recipient.') }}
    </p>
</div>
