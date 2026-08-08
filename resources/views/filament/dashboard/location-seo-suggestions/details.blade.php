@php
    $evidence = $record->evidence ?? [];
    $keywords = $record->suggested_local_keywords ?? $record->suggested_keywords ?? [];
    $hashtags = $record->suggested_hashtags ?? [];
    $seoNotes = $record->seo_notes ?? [];
    $warnings = $record->compliance_warnings ?? [];
    $outline = $record->suggested_article_outline ?? [];
    $isProfileOpt = $record->suggestion_type === 'profile_optimization';
    $needsVerification = in_array($record->suggestion_type, ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service'], true);
    $hasConditionalWarning = filled($warnings) && collect($warnings)->contains(fn ($w) => str_contains((string) $w, 'Growth Plan'));
    $shouldVerify = $needsVerification || $hasConditionalWarning;
    $hasPostContent = filled($record->suggested_post_text);
    $hasShortContent = filled($record->suggested_post_short_text);
    $hasArticleContent = filled($record->suggested_article_text);
    $hasPhotoBrief = filled($record->suggested_photo_brief);
    $hasSeoContent = filled($keywords) || filled($hashtags) || filled($record->suggested_cta) || $record->seo_score !== null || filled($seoNotes);
    $hasEvidence = filled($evidence);
@endphp

<div class="space-y-5" data-location-seo-suggestion-details>
    {{-- Advisory banner --}}
    <div class="rounded-lg bg-sky-50 px-4 py-2.5 text-sm text-sky-900 ring-1 ring-sky-700/20 dark:bg-sky-500/10 dark:text-sky-100 dark:ring-sky-400/30">
        {{ __('Greplio provides draft marketing content only. Confirm accuracy before publishing. Greplio does not post to Google automatically.') }}
    </div>

    {{-- Action header --}}
    <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ $recommendedAction }}</h2>
        <div class="mt-2 flex flex-wrap items-center gap-2 text-xs">
            <span class="inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 font-medium text-gray-700 dark:bg-white/10 dark:text-gray-300">{{ $record->location?->name }}</span>
            <span class="inline-flex items-center rounded-md bg-{{ match($record->priority) { 'critical' => 'red', 'high' => 'amber', 'medium' => 'blue', default => 'gray' } }}-100 px-2 py-0.5 font-medium text-{{ match($record->priority) { 'critical' => 'red', 'high' => 'amber', 'medium' => 'blue', default => 'gray' } }}-700 dark:bg-{{ match($record->priority) { 'critical' => 'red', 'high' => 'amber', 'medium' => 'blue', default => 'gray' } }}-500/20 dark:text-{{ match($record->priority) { 'critical' => 'red', 'high' => 'amber', 'medium' => 'blue', default => 'gray' } }}-400">{{ str($record->priority)->headline() }}</span>
            <span class="inline-flex items-center rounded-md bg-{{ match($record->status) { 'completed' => 'green', 'planned' => 'blue', 'dismissed' => 'gray', default => 'amber' } }}-100 px-2 py-0.5 font-medium text-{{ match($record->status) { 'completed' => 'green', 'planned' => 'blue', 'dismissed' => 'gray', default => 'amber' } }}-700 dark:bg-{{ match($record->status) { 'completed' => 'green', 'planned' => 'blue', 'dismissed' => 'gray', default => 'amber' } }}-500/20 dark:text-{{ match($record->status) { 'completed' => 'green', 'planned' => 'blue', 'dismissed' => 'gray', default => 'amber' } }}-400">{{ str($record->status)->headline() }}</span>
            @if ($record->suggested_timing)
                <span class="text-gray-500 dark:text-gray-400">{{ $record->suggested_timing }}</span>
            @elseif ($record->suggested_posting_date)
                <span class="text-gray-500 dark:text-gray-400">{{ $record->suggested_posting_date->toDateString() }}</span>
            @endif
        </div>
    </div>

    {{-- What to do --}}
    <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('What to do') }}</h3>
        <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $nextStep }}</p>
        @if ($record->suggested_timing)
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $record->suggested_timing }}</p>
        @endif
    </div>

    {{-- Why it matters --}}
    <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Why it matters') }}</h3>
        <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $whyItMatters }}</p>
        @if ($hasEvidence)
            <div class="mt-2 space-y-1">
                @foreach ($evidence as $row)
                    <p class="flex items-start gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                        <span class="mt-0.5 h-1.5 w-1.5 shrink-0 rounded-full bg-gray-400 dark:bg-gray-500"></span>
                        <span>{{ $row['detail'] ?? '-' }}</span>
                    </p>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Verify before publishing --}}
    @if ($shouldVerify)
        <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 dark:border-amber-500/20 dark:bg-amber-500/10">
            <h3 class="text-sm font-semibold text-amber-900 dark:text-amber-100">{{ __('Verify before publishing') }}</h3>
            <ul class="mt-1 space-y-0.5 text-sm text-amber-800 dark:text-amber-200">
                <li class="flex items-start gap-1.5">
                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-amber-500"></span>
                    {{ __('Confirm hours, pricing, offers, or event details are accurate.') }}
                </li>
                @if ($hasConditionalWarning)
                    <li class="flex items-start gap-1.5">
                        <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-amber-500"></span>
                        {{ __('This was not matched to a Growth Plan item. Verify with your team before posting.') }}
                    </li>
                @endif
                <li class="flex items-start gap-1.5">
                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-amber-500"></span>
                    {{ __('Use only real photos you have rights to publish.') }}
                </li>
                <li class="flex items-start gap-1.5">
                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-amber-500"></span>
                    {{ __('Do not make unverified claims or guarantees.') }}
                </li>
            </ul>
        </div>
    @endif

    {{-- Copy content --}}
    @php
        $hasAnyCopyContent = $hasPostContent || $hasShortContent || $hasArticleContent || $hasPhotoBrief || filled($outline);
    @endphp

    @if ($hasAnyCopyContent)
        <div class="space-y-4">
            @if ($isProfileOpt)
                <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Manual update required') }}</h3>
                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ __('Update this field directly in Google Business Profile. Greplio cannot update your profile automatically.') }}</p>
                </div>
                @if ($hasPostContent)
                    <div class="rounded-lg border border-dashed border-gray-300 bg-gray-50/50 p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-sm font-semibold text-gray-500 dark:text-gray-400">{{ __('Optional follow-up post') }}</h3>
                        <p class="mt-0.5 text-xs text-gray-400 dark:text-gray-500">{{ __('After updating the profile, you may want to post this to announce the update.') }}</p>
                        <div class="mt-3">
                            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $postTextId, 'label' => __(' '), 'text' => $record->suggested_post_text])
                        </div>
                    </div>
                @endif
            @else
                @if ($hasPostContent)
                    <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Google Business Profile post') }}</h3>
                        <div class="mt-2">
                            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $postTextId, 'label' => __(' '), 'text' => $record->suggested_post_text])
                        </div>
                    </div>
                @endif

                @if ($hasShortContent)
                    <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Short version') }}</h3>
                        <div class="mt-2">
                            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $shortTextId, 'label' => __(' '), 'text' => $record->suggested_post_short_text])
                        </div>
                    </div>
                @endif

                @if ($hasArticleContent)
                    <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Article / blog version') }}</h3>
                        <div class="mt-2">
                            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $articleTextId, 'label' => __(' '), 'text' => $record->suggested_article_text])
                        </div>
                    </div>
                @elseif (filled($outline))
                    <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Article outline') }}</h3>
                        <div class="mt-2">
                            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $articleOutlineId, 'label' => __('Suggested Article Outline'), 'text' => collect($outline)->map(fn ($line) => '- '.$line)->implode("\n")])
                        </div>
                    </div>
                @endif

                @if ($hasPhotoBrief)
                    <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
                        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Photo brief') }}</h3>
                        <div class="mt-2">
                            @include('filament.dashboard.review-reportability.copy-block', ['elementId' => $photoBriefId, 'label' => __(' '), 'text' => $record->suggested_photo_brief])
                        </div>
                    </div>
                @endif
            @endif
        </div>
    @else
        <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 dark:border-amber-500/20 dark:bg-amber-500/10">
            <p class="text-sm text-amber-800 dark:text-amber-200">{{ __('No ready-to-copy content is available for this suggestion. Review or regenerate it before publishing.') }}</p>
        </div>
    @endif

    {{-- SEO support --}}
    @if ($hasSeoContent && ($hasAnyCopyContent || $isProfileOpt))
        <div class="rounded-lg border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('SEO support') }}</h3>
            <div class="mt-2 grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
                @if (filled($keywords))
                    <div>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Local keywords') }}</span>
                        <p class="text-gray-700 dark:text-gray-300">{{ implode(', ', $keywords) }}</p>
                    </div>
                @endif
                @if (filled($hashtags))
                    <div>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Hashtags') }}</span>
                        <p class="text-gray-700 dark:text-gray-300">{{ implode(' ', $hashtags) }}</p>
                    </div>
                @endif
                @if (filled($record->suggested_cta))
                    <div>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('CTA') }}</span>
                        <p class="text-gray-700 dark:text-gray-300">{{ $record->suggested_cta }}</p>
                    </div>
                @endif
                @if ($record->seo_score !== null)
                    <div>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('SEO score') }}</span>
                        <p class="text-gray-700 dark:text-gray-300">{{ $record->seo_score }}/100</p>
                    </div>
                @endif
                @if (filled($seoNotes))
                    <div class="col-span-2">
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('SEO notes') }}</span>
                        <p class="text-gray-700 dark:text-gray-300">{{ implode(', ', $seoNotes) }}</p>
                    </div>
                @endif
                @if (filled($record->suggested_alt_text))
                    <div class="col-span-2">
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Alt text') }}</span>
                        <p class="text-gray-700 dark:text-gray-300">{{ $record->suggested_alt_text }}</p>
                    </div>
                @endif
            </div>
        </div>
    @endif

    {{-- Verification checklist --}}
    <div class="rounded-lg border border-gray-950/10 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Publishing checklist') }}</h3>
        <ul class="mt-1 space-y-0.5 text-sm text-gray-700 dark:text-gray-300">
            <li class="flex items-start gap-1.5">
                <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-gray-400 dark:bg-gray-500"></span>
                {{ __('Confirm all details before publishing or updating.') }}
            </li>
            <li class="flex items-start gap-1.5">
                <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-gray-400 dark:bg-gray-500"></span>
                {{ __('Use only real photos you have rights to publish.') }}
            </li>
            <li class="flex items-start gap-1.5">
                <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-gray-400 dark:bg-gray-500"></span>
                {{ __('Publish or update manually in Google Business Profile.') }}
            </li>
            <li class="flex items-start gap-1.5">
                <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-gray-400 dark:bg-gray-500"></span>
                {{ __('Mark planned or completed in Greplio afterward.') }}
            </li>
        </ul>
    </div>
</div>
