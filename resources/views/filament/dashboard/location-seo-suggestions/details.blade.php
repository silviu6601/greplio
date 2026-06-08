@php
    $evidence = $record->evidence ?? [];
    $keywords = $record->suggested_local_keywords ?? $record->suggested_keywords ?? [];
    $hashtags = $record->suggested_hashtags ?? [];
    $seoNotes = $record->seo_notes ?? [];
    $warnings = $record->compliance_warnings ?? [];
    $outline = $record->suggested_article_outline ?? [];
@endphp

<div class="space-y-6" data-location-seo-suggestion-details>
    <section class="rounded-lg bg-sky-50 px-4 py-3 text-sm text-sky-900 ring-1 ring-sky-700/20 dark:bg-sky-500/10 dark:text-sky-100 dark:ring-sky-400/30">
        {{ __('Greplio provides draft marketing content only. Confirm accuracy before publishing. Greplio does not post to Google automatically.') }}
    </section>

    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Recommendation Summary') }}</h3>
        <div class="overflow-hidden rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
            <table class="w-full table-fixed divide-y divide-gray-950/10 text-sm dark:divide-white/10">
                <tbody class="divide-y divide-gray-950/10 dark:divide-white/10">
                    <tr><th class="w-48 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Location') }}</th><td class="px-3 py-2">{{ $record->location?->name }}</td></tr>
                    <tr><th class="w-48 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Type') }}</th><td class="px-3 py-2">{{ str($record->suggestion_type)->replace('_', ' ')->headline() }}</td></tr>
                    <tr><th class="w-48 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Priority') }}</th><td class="px-3 py-2">{{ str($record->priority)->headline() }}</td></tr>
                    <tr><th class="w-48 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Post Title / Campaign') }}</th><td class="px-3 py-2">{{ $record->suggested_post_title ?: $record->title }}</td></tr>
                    <tr><th class="w-48 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Summary') }}</th><td class="px-3 py-2">{{ $record->summary }}</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    @if (filled($record->suggested_post_text))
        <section class="space-y-2">
            <div>
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Ready-to-Copy Post') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Google Business Profile Post') }}</p>
            </div>
            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $postTextId, 'label' => __('Google Business Profile Post'), 'text' => $record->suggested_post_text])
        </section>
    @endif

    @if (filled($record->suggested_post_short_text))
        <section class="space-y-2">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Short Version') }}</h3>
            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $shortTextId, 'label' => __('Short Version'), 'text' => $record->suggested_post_short_text])
        </section>
    @endif

    @if (filled($record->suggested_article_text))
        <section class="space-y-2">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Article / Blog Version') }}</h3>
            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $articleTextId, 'label' => __('Article / Blog Version'), 'text' => $record->suggested_article_text])
        </section>
    @elseif (filled($outline))
        @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $articleOutlineId, 'label' => __('Suggested Article Outline'), 'text' => collect($outline)->map(fn ($line) => '- '.$line)->implode("\n")])
    @endif

    @if (filled($record->suggested_photo_brief))
        <section class="space-y-2">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Photo Brief') }}</h3>
            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $photoBriefId, 'label' => __('Photo Brief'), 'text' => $record->suggested_photo_brief])
        </section>
    @endif

    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('SEO Elements') }}</h3>
        <div class="overflow-hidden rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
            <table class="w-full table-fixed divide-y divide-gray-950/10 text-sm dark:divide-white/10">
                <tbody class="divide-y divide-gray-950/10 dark:divide-white/10">
                    <tr><th class="w-56 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Suggested local keywords') }}</th><td class="px-3 py-2">{{ filled($keywords) ? implode(', ', $keywords) : '-' }}</td></tr>
                    <tr><th class="w-56 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Suggested hashtags') }}</th><td class="px-3 py-2">{{ filled($hashtags) ? implode(' ', $hashtags) : '-' }}</td></tr>
                    <tr><th class="w-56 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('CTA') }}</th><td class="px-3 py-2">{{ $record->suggested_cta ?: '-' }}</td></tr>
                    <tr><th class="w-56 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Posting date/time') }}</th><td class="px-3 py-2">{{ $record->suggested_posting_date?->toDateString() ?: '-' }} {{ $record->suggested_posting_time ?: '' }}</td></tr>
                    <tr><th class="w-56 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('SEO score') }}</th><td class="px-3 py-2">{{ $record->seo_score === null ? '-' : $record->seo_score.'/100' }}</td></tr>
                    <tr><th class="w-56 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Alt text') }}</th><td class="px-3 py-2">{{ $record->suggested_alt_text ?: '-' }}</td></tr>
                    <tr><th class="w-56 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('SEO notes') }}</th><td class="px-3 py-2">{{ filled($seoNotes) ? implode(' ', $seoNotes) : '-' }}</td></tr>
                    <tr><th class="w-56 bg-gray-50 px-3 py-2 text-left dark:bg-white/5">{{ __('Compliance warnings') }}</th><td class="px-3 py-2">{{ filled($warnings) ? implode(' ', $warnings) : '-' }}</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Why This Works') }}</h3>
        <p class="text-sm text-gray-700 dark:text-gray-300">{{ $record->reason ?: __('This draft is based on public Business Profile, review, growth plan, event, or seasonal signals.') }}</p>
        <div class="overflow-x-auto rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
            <table class="min-w-full divide-y divide-gray-950/10 text-sm dark:divide-white/10">
                <thead class="bg-gray-50 dark:bg-white/5"><tr><th class="px-3 py-2 text-left">{{ __('Source type') }}</th><th class="px-3 py-2 text-left">{{ __('Source title') }}</th><th class="px-3 py-2 text-left">{{ __('Date') }}</th><th class="px-3 py-2 text-left">{{ __('Source domain') }}</th><th class="px-3 py-2 text-left">{{ __('Local SEO reasoning') }}</th></tr></thead>
                <tbody class="divide-y divide-gray-950/10 dark:divide-white/10">
                    @forelse ($evidence as $row)
                        <tr><td class="px-3 py-2">{{ $row['source'] ?? '-' }}</td><td class="px-3 py-2">{{ $row['detail'] ?? '-' }}</td><td class="px-3 py-2">{{ $record->source_event_date?->toDateString() ?: '-' }}</td><td class="px-3 py-2">{{ $record->source_domain ?: '-' }}</td><td class="px-3 py-2">{{ $record->reason ?: __('Grounds the post in real local/profile/review signals.') }}</td></tr>
                    @empty
                        <tr><td colspan="5" class="px-3 py-2">{{ __('No evidence rows stored.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="space-y-2">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Manual Steps') }}</h3>
        <ol class="list-decimal space-y-1 rounded-lg bg-gray-50 px-8 py-4 text-sm text-gray-800 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-200 dark:ring-white/10">
            @foreach ($manualSteps as $step)
                <li>{{ $step }}</li>
            @endforeach
        </ol>
    </section>
</div>
