<div class="space-y-5">
    @if($draft && $draft->suggested_post_text)
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Suggested SEO post') }}</h3>
        <div class="mt-2 rounded-lg bg-gray-50 p-4 dark:bg-gray-800">
            <p class="text-sm text-gray-800 dark:text-gray-200 whitespace-pre-wrap">{{ $draft->suggested_post_text }}</p>
            @if($draft->suggested_post_short_text)
                <p class="mt-2 text-xs text-gray-500">{{ __('Short version') }}: {{ $draft->suggested_post_short_text }}</p>
            @endif
            @if($draft->suggested_cta)
                <p class="mt-1 text-xs text-gray-500">{{ __('CTA') }}: {{ $draft->suggested_cta }}</p>
            @endif
        </div>
    </div>

    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Why this fits') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $meta['applicability_reason'] ?? __('Review to confirm fit.') }}</p>
    </div>

    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('What to verify') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $meta['what_to_verify'] ?? __('Review before publishing.') }}</p>
    </div>
    @else
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Fit assessment') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $meta['skipped_reason'] ?? $meta['applicability_reason'] ?? __('No draft generated for this source.') }}</p>
    </div>
    @endif

    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Source') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $record->title }}</p>
        @if($record->source_url)
            <a href="{{ $record->source_url }}" target="_blank" class="mt-1 inline-block text-xs text-blue-600 hover:underline">{{ $record->source_domain }}</a>
        @endif
        @if($record->event_date)
            <p class="mt-1 text-xs text-gray-400">{{ $record->event_date->toDateString() }}</p>
        @endif
    </div>

    <div class="rounded-lg border border-blue-200 bg-blue-50 p-3 dark:border-blue-500/20 dark:bg-blue-500/10">
        <p class="text-xs text-blue-700 dark:text-blue-400">{{ __('Internal draft only. Review before publishing. Greplio never auto-publishes.') }}</p>
    </div>
</div>
