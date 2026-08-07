@php
use App\Models\LocationSeoEventOpportunity;
/** @var LocationSeoEventOpportunity $record */
$draft = $record->suggestions->first();
$isSourcePage = $record->event_record_type === 'event_source_page';
@endphp

<div class="space-y-6">
    {{-- 1. Suggested Post Draft --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Suggested post draft') }}</h3>
        @if($draft === null)
            <p class="mt-2 text-sm text-gray-500">{{ __('No draft has been generated from this opportunity yet.') }}</p>
        @else
            <div class="mt-2 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                @if($draft->suggested_post_text)
                    <pre class="whitespace-pre-wrap text-sm text-gray-800 dark:text-gray-200 font-sans">{{ $draft->suggested_post_text }}</pre>
                @endif
                @if($draft->suggested_post_short_text)
                    <div class="mt-2 rounded bg-gray-100 p-2 text-xs text-gray-600 dark:bg-white/5 dark:text-gray-400">
                        <strong>{{ __('Short version:') }}</strong> {{ $draft->suggested_post_short_text }}
                    </div>
                @endif
                @if($draft->suggested_cta)
                    <p class="mt-2 text-xs text-indigo-600 dark:text-indigo-400">
                        <strong>{{ __('CTA:') }}</strong> {{ $draft->suggested_cta }}
                    </p>
                @endif
                @if($draft->suggested_photo_brief)
                    <p class="mt-1 text-xs text-gray-500">
                        <strong>{{ __('Photo:') }}</strong> {{ $draft->suggested_photo_brief }}
                    </p>
                @endif

                <button
                    type="button"
                    onclick="navigator.clipboard.writeText(this.parentElement.querySelector('pre').textContent)"
                    class="mt-3 inline-flex items-center gap-1 rounded bg-indigo-100 px-3 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-200 dark:bg-indigo-500/20 dark:text-indigo-400"
                >
                    {{ __('Copy draft') }}
                </button>
            </div>
        @endif
    </div>

    {{-- 2. Review Checklist --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Review checklist') }}</h3>
        <ul class="mt-2 list-disc pl-5 space-y-0.5 text-sm text-gray-600 dark:text-gray-400">
            @if($isSourcePage)
                <li>{{ __('Confirm one event/date from the source before publishing') }}</li>
                <li>{{ __('Do not claim a specific event unless verified') }}</li>
            @else
                <li>{{ __('Confirm event details and date are correct') }}</li>
            @endif
            <li>{{ __('Confirm it fits Brand Voice and business type') }}</li>
            <li>{{ __('Confirm no forbidden phrases') }}</li>
            <li>{{ __('Publish manually only — Greplio never auto-publishes') }}</li>
        </ul>
    </div>

    {{-- 3. Why This Fits --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Why this fits') }}</h3>
        <div class="mt-2 space-y-1 text-sm text-gray-600 dark:text-gray-400">
            <p><strong>{{ __('Business type:') }}</strong> {{ str_replace('_', ' ', (string) ($record->tenant?->industryOnboardingSetting?->industry ?? 'other')) }}</p>
            <p><strong>{{ __('Fit:') }}</strong> {{ str_replace('_', ' ', (string) $record->business_fit) }}</p>
            <p>
                @if($isSourcePage)
                    {{ __('This source page covers local events in your area — useful for nightlife context.') }}
                @else
                    {{ __('This event is relevant to local customers and fits a bar/pub audience.') }}
                @endif
            </p>
        </div>
    </div>

    {{-- Source page warning --}}
    @if($isSourcePage && $draft !== null)
        <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 dark:border-amber-500/20 dark:bg-amber-500/10">
            <p class="text-sm font-semibold text-amber-700 dark:text-amber-400">{{ __('Source-page draft') }}</p>
            <p class="mt-1 text-sm text-amber-600 dark:text-amber-500">{{ __('This draft was generated from an event source page, not one confirmed event. Verify details before publishing.') }}</p>
        </div>
    @endif

    {{-- 4. Source --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Source') }}</h3>
        <div class="mt-2 space-y-1 text-xs text-gray-500">
            @if($record->source_url)
                <p><strong>URL:</strong> <a href="{{ $record->source_url }}" target="_blank" class="text-indigo-600 underline">{{ $record->source_url }}</a></p>
            @endif
            <p><strong>Domain:</strong> {{ $record->source_domain ?? __('none') }}</p>
            <p><strong>Date:</strong> {{ $record->event_date?->toDateString() ?? __('no specific date') }}</p>
            <p><strong>Title:</strong> {{ $record->title }}</p>
            @if($isSourcePage)
                <p class="text-amber-600 dark:text-amber-400">{{ __('This is a source page — pick a specific event before treating as confirmed.') }}</p>
            @endif
        </div>
    </div>

    {{-- 5. Generated Draft Metadata --}}
    @if($draft !== null)
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Draft metadata') }}</h3>
        <div class="mt-2 space-y-1 text-xs text-gray-500">
            <p><strong>Status:</strong> {{ str_replace('_', ' ', (string) $draft->status) }}</p>
            <p><strong>Provider:</strong> {{ $draft->ai_provider ?? 'manual' }}</p>
            @if($draft->ai_model)
                <p><strong>Model:</strong> {{ $draft->ai_model }}</p>
            @endif
            <p><strong>Generated:</strong> {{ $draft->generated_at?->diffForHumans() ?? 'unknown' }}</p>
            @if($draft->content_quality_flags)
                <p><strong>Flags:</strong> {{ implode(', ', $draft->content_quality_flags) }}</p>
            @endif
            @php $needsCheck = data_get($draft->metadata, 'needs_source_check', false); @endphp
            @if($needsCheck)
                <p class="text-amber-600 dark:text-amber-400">{{ __('Needs source check before publishing') }}</p>
            @endif
        </div>
    </div>
    @endif

    {{-- 6. Safety --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Safety') }}</h3>
        <div class="mt-2 text-xs text-gray-500 space-y-1">
            <p>{{ __('Greplio generates internal drafts only. It never publishes automatically.') }}</p>
            <p>{{ __('Human review is required before any post goes live.') }}</p>
        </div>
    </div>
</div>
