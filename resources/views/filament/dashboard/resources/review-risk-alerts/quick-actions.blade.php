<div class="flex flex-wrap items-center gap-3">
    {{-- Open original review --}}
    @if($openReviewUrl)
        <a href="{{ $openReviewUrl }}" target="_blank" rel="noopener noreferrer"
           class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-950/10 transition hover:bg-gray-50 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/10">
            <x-filament::icon icon="heroicon-o-arrow-top-right-on-square" class="size-5" />
            <span>{{ __('Open original review') }}</span>
        </a>
    @endif

    {{-- Reviews & A.I. Replies --}}
    @if($reviewsUrl)
        <a href="{{ $reviewsUrl }}"
           class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-950/10 transition hover:bg-gray-50 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/10">
            <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="size-5" />
            <span>{{ __('Reviews & A.I. Replies') }}</span>
        </a>
    @endif

    {{-- Copy suggested reply or reply guidance --}}
    @if($copyReplyText)
    <button type="button" x-data
            x-on:click="
                navigator.clipboard.writeText($el.dataset.copyText).then(() => {
                    $dispatch('notify', {
                        type: 'success',
                        message: '{{ __('Copied to clipboard') }}',
                    })
                })
            "
            data-copy-text="{{ $copyReplyText }}"
            class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-950/10 transition hover:bg-gray-50 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/10">
        <x-filament::icon icon="heroicon-o-clipboard-document" class="size-5" />
        <span>{{ $copyReplyLabel }}</span>
    </button>
    @endif

    {{-- Copy action plan --}}
    <button type="button" x-data
            x-on:click="
                navigator.clipboard.writeText($el.dataset.copyText).then(() => {
                    $dispatch('notify', {
                        type: 'success',
                        message: '{{ __('Copied to clipboard') }}',
                    })
                })
            "
            data-copy-text="{{ $copyActionPlanText }}"
            class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-950/10 transition hover:bg-gray-50 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/10">
        <x-filament::icon icon="heroicon-o-clipboard-document-list" class="size-5" />
        <span>{{ __('Copy action plan') }}</span>
    </button>

    {{-- Mark resolved --}}
    @if($canResolve)
        <button type="button"
                wire:click="markResolved"
                class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-green-50 px-3 py-2 text-sm font-medium text-green-700 ring-1 ring-green-600/10 transition hover:bg-green-100 dark:bg-green-400/10 dark:text-green-400 dark:ring-green-400/20 dark:hover:bg-green-400/20">
            <x-filament::icon icon="heroicon-o-check-circle" class="size-5" />
            <span>{{ __('Mark resolved') }}</span>
        </button>
    @endif

    {{-- Dismiss --}}
    @if($canDismiss)
        <button type="button"
                wire:click="dismiss"
                class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-white px-3 py-2 text-sm font-medium text-gray-700 ring-1 ring-gray-950/10 transition hover:bg-gray-50 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10 dark:hover:bg-white/10">
            <x-filament::icon icon="heroicon-o-x-circle" class="size-5" />
            <span>{{ __('Dismiss') }}</span>
        </button>
    @endif
</div>
