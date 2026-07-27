<div class="mt-3 flex items-center justify-end gap-3">
    @if($reviewsUrl ?? null)
        <a href="{{ $reviewsUrl }}"
           class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-3 py-1.5 text-sm font-medium text-gray-600 ring-1 ring-gray-950/10 transition hover:bg-gray-50 dark:bg-white/5 dark:text-gray-400 dark:ring-white/10 dark:hover:bg-white/10">
            <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="size-4" />
            <span>{{ __('Reviews & A.I. Replies') }}</span>
        </a>
    @endif
    <button type="button" x-data
            x-on:click="
                navigator.clipboard.writeText($el.dataset.copyText).then(() => {
                    $dispatch('notify', {
                        type: 'success',
                        message: '{{ __('Copied to clipboard') }}',
                    })
                })
            "
            data-copy-text="{{ $copyText }}"
            class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-blue-50 px-3 py-1.5 text-sm font-medium text-blue-700 ring-1 ring-blue-600/10 transition hover:bg-blue-100 dark:bg-blue-400/10 dark:text-blue-400 dark:ring-blue-400/20 dark:hover:bg-blue-400/20">
        <x-filament::icon icon="heroicon-o-clipboard-document" class="size-4" />
        <span>{{ $copyLabel }}</span>
    </button>
</div>
