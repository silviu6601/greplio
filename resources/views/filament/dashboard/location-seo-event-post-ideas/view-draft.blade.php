<div class="space-y-6">
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Suggested Google post') }}</h3>
        <div class="mt-2 rounded-lg bg-gray-50 p-4 dark:bg-gray-800">
            <p class="text-sm text-gray-800 dark:text-gray-200 whitespace-pre-wrap">{{ $idea->suggested_post_text }}</p>
            @if($idea->suggested_post_short_text)
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Short version') }}: {{ $idea->suggested_post_short_text }}</p>
            @endif
            @if($idea->suggested_cta)
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('CTA') }}: {{ $idea->suggested_cta }}</p>
            @endif
            @if($idea->suggested_photo_brief)
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Photo') }}: {{ $idea->suggested_photo_brief }}</p>
            @endif
        </div>
    </div>

    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Why this helps') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $idea->why_this_helps }}</p>
        @if($idea->brand_voice_business_type)
            <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">{{ __('Business type') }}: {{ str($idea->brand_voice_business_type)->replace('_', ' ')->headline() }}</p>
        @endif
    </div>

    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('What to verify') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $idea->what_to_verify }}</p>
        @if($idea->needs_source_check)
            <p class="mt-1 text-xs text-amber-600 dark:text-amber-400">{{ __('Based on general event source pages — verify before publishing.') }}</p>
        @endif
    </div>

    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Sources behind this idea') }}</h3>
        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ trans_choice(':count source|:count sources', $idea->source_count) }}</p>
        @if($idea->source_domains)
            <ul class="mt-1 list-disc list-inside text-xs text-gray-400 dark:text-gray-500">
                @foreach(array_slice($idea->source_domains, 0, 10) as $domain)
                    <li>{{ $domain }}</li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="rounded-lg border border-blue-200 bg-blue-50 p-3 dark:border-blue-500/20 dark:bg-blue-500/10">
        <p class="text-xs text-blue-700 dark:text-blue-400">
            {{ __('Internal draft only. Copy and publish manually in Google Business Profile. Greplio never auto-publishes.') }}
        </p>
    </div>
</div>
