<div class="rounded-lg bg-blue-50 px-4 py-3 text-sm leading-6 text-blue-950 ring-1 ring-blue-950/10 dark:bg-blue-400/10 dark:text-blue-400 dark:ring-blue-400/20">
    <p class="mb-2">{{ __('No Greplio suggested reply is available for this review yet.') }}</p>
    @if($reviewsUrl)
        <a href="{{ $reviewsUrl }}"
           class="fi-btn relative inline-flex items-center justify-center gap-1.5 rounded-lg bg-blue-100 px-3 py-1.5 text-sm font-medium text-blue-700 transition hover:bg-blue-200 dark:bg-blue-400/20 dark:text-blue-300 dark:hover:bg-blue-400/30">
            <x-filament::icon icon="heroicon-o-chat-bubble-left-right" class="size-4" />
            <span>{{ __('Open Reviews & A.I. Replies') }}</span>
        </a>
    @endif
</div>
