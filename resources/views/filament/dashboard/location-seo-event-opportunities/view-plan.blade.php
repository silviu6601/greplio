@php
use App\Models\LocationSeoEventOpportunity;
/** @var LocationSeoEventOpportunity $record */
@endphp

<div class="space-y-6">
    {{-- Opportunity Summary --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Opportunity') }}</h3>
        <div class="mt-2 space-y-1 text-sm">
            <p><strong>{{ $record->title }}</strong></p>
            <p class="text-gray-500">{{ $record->location?->name }}</p>
            <p>
                <span class="text-gray-500">{{ __('Date:') }}</span>
                {{ $record->event_date?->toDateString() ?? __('No specific date') }}
                @if($record->date_text_raw)
                    <span class="text-xs text-gray-400">({{ $record->date_text_raw }})</span>
                @endif
            </p>
            <p class="text-gray-400 text-xs">{{ $record->source_domain }} · {{ str_replace('_', ' ', (string) $record->source_type) }}</p>
        </div>
    </div>

    {{-- Verdict / Should I use this? --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">
            @if($record->owner_action_v2 === 'source_draft_needs_verification')
                {{ __('Verdict') }}
            @else
                {{ __('Should I use this?') }}
            @endif
        </h3>
        <div class="mt-2 rounded-lg border p-3 text-sm
            @if($record->owner_action === 'use_this') border-green-200 bg-green-50 dark:border-green-500/20 dark:bg-green-500/10
            @elseif($record->owner_action === 'check_first') border-amber-200 bg-amber-50 dark:border-amber-500/20 dark:bg-amber-500/10
            @elseif($record->owner_action_v2 === 'source_draft_needs_verification') border-red-200 bg-red-50 dark:border-red-500/20 dark:bg-red-500/10
            @else border-gray-200 bg-gray-50 dark:border-gray-500/20 dark:bg-gray-500/10
            @endif">
            <span class="font-semibold
                @if($record->owner_action === 'use_this') text-green-700 dark:text-green-400
                @elseif($record->owner_action === 'check_first') text-amber-700 dark:text-amber-400
                @elseif($record->owner_action_v2 === 'source_draft_needs_verification') text-red-700 dark:text-red-400
                @else text-gray-600 dark:text-gray-400
                @endif">
                @if($record->owner_action_v2 === 'source_draft_needs_verification')
                    {{ __('Draft needs source check') }}
                @else
                    {{ match($record->owner_action) {
                        'use_this' => __('Use this'),
                        'check_first' => __('Check first'),
                        'not_a_good_fit' => __('Skip'),
                        'historical' => __('Historical'),
                        default => (string) str($record->owner_action)->replace('_', ' ')->headline(),
                    } }}
                @endif
            </span>
            <p class="mt-1 text-gray-600 dark:text-gray-400">{{ $record->owner_explanation }}</p>
            <p class="mt-1 text-xs text-gray-500">
                {{ __('Fit:') }} {{ str_replace('_', ' ', (string) $record->business_fit) }} ·
                {{ __('Quality:') }} {{ $record->quality_score }}
            </p>
        </div>
    </div>

    {{-- What to do next --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('What to do next') }}</h3>
        <div class="mt-2 space-y-1 text-sm">
            <p class="font-medium">{{ $record->owner_next_step }}</p>
            @if($record->owner_action_v2 === 'source_draft_needs_verification')
                <ul class="list-disc pl-5 space-y-0.5 text-gray-600 dark:text-gray-400">
                    <li>{{ __('Open the source page') }}</li>
                    <li>{{ __('Pick one specific event with a clear name and date') }}</li>
                    <li>{{ __('Click "Create event from source"') }}</li>
                    <li>{{ __('Generate a new draft from that specific event') }}</li>
                    <li>{{ __('Review manually before publishing') }}</li>
                </ul>
            @else
                <ul class="list-disc pl-5 space-y-0.5 text-gray-600 dark:text-gray-400">
                    <li>{{ __('Open the source and confirm the event details') }}</li>
                    <li>{{ __('Confirm it fits your business before generating') }}</li>
                    @if(in_array($record->owner_action, ['use_this', 'check_first']))
                    <li>{{ __('Generate a draft post from this opportunity') }}</li>
                    @endif
                    <li>{{ __('Review the draft carefully') }}</li>
                    <li>{{ __('Publish manually in Google Business Profile') }}</li>
                </ul>
            @endif
            @if($record->suggestions->isNotEmpty())
                <p class="mt-1 text-xs
                    @if($record->owner_action_v2 === 'source_draft_needs_verification') text-red-600 dark:text-red-400
                    @else text-green-600 dark:text-green-400
                    @endif">
                    @if($record->owner_action_v2 === 'source_draft_needs_verification')
                        <span class="font-semibold">{{ __('Source-page draft — verify before use') }}</span>
                        ·
                    @endif
                    {{ __(':count draft(s) already generated from this opportunity', ['count' => $record->suggestions->count()]) }}
                </p>
            @endif
        </div>
    </div>

    {{-- Generated drafts --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Generated drafts') }}</h3>
        @if($record->suggestions->isEmpty())
            <p class="mt-2 text-sm text-gray-500">{{ __('No draft has been generated from this opportunity yet.') }}</p>
        @else
            <div class="mt-2 space-y-3">
                @foreach($record->suggestions as $suggestion)
                    <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                        <div class="flex items-center justify-between">
                            <span class="font-medium">{{ $suggestion->title }}</span>
                            <span class="text-xs
                                @if($suggestion->status === 'suggested') text-blue-600
                                @elseif($suggestion->status === 'needs_verification') text-amber-600
                                @elseif($suggestion->status === 'completed') text-green-600
                                @else text-gray-500
                                @endif">
                                {{ str_replace('_', ' ', (string) $suggestion->status) }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-gray-500">
                            {{ $suggestion->suggestion_type }} ·
                            {{ $suggestion->generated_at?->diffForHumans() }}
                            @if($suggestion->ai_provider)
                                · {{ $suggestion->ai_provider }}
                            @endif
                        </p>
                        @if($suggestion->content_quality_flags)
                            <p class="mt-1 text-xs text-amber-600 dark:text-amber-400">
                                {{ implode(', ', $suggestion->content_quality_flags) }}
                            </p>
                        @endif
                        @if($suggestion->suggested_post_text)
                            <div class="mt-2 rounded bg-gray-100 p-2 text-xs text-gray-700 dark:bg-white/5 dark:text-gray-300 max-h-32 overflow-y-auto">
                                {{ $suggestion->suggested_post_text }}
                            </div>
                        @endif
                        @if($suggestion->compliance_warnings)
                            <div class="mt-1 text-xs text-red-600 dark:text-red-400">
                                @foreach($suggestion->compliance_warnings as $warning)
                                    <p>⚠ {{ $warning }}</p>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    {{-- Source evidence --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Source evidence') }}</h3>
        <div class="mt-2 space-y-1 text-xs text-gray-500">
            @if($record->source_url)
                <p><strong>URL:</strong> <a href="{{ $record->source_url }}" target="_blank" class="text-indigo-600 underline">{{ $record->source_url }}</a></p>
            @endif
            <p><strong>Domain:</strong> {{ $record->source_domain ?? __('none') }}</p>
            <p><strong>Kind:</strong> {{ str_replace('_', ' ', (string) $record->opportunity_kind) }}</p>
            <p><strong>Date parse confidence:</strong> {{ $record->date_parse_confidence }}%</p>
            @if($record->duplicate_count > 1)
                <p><strong>Duplicate:</strong> {{ __('non-canonical (hidden)') }}</p>
            @endif
            <p><strong>Quality flags:</strong> {{ implode(', ', $record->quality_flags ?? []) ?: __('none') }}</p>
        </div>
    </div>

    {{-- Safety --}}
    <div>
        <h3 class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ __('Safety') }}</h3>
        <div class="mt-2 text-xs text-gray-500 space-y-1">
            <p><strong>{{ __('Business type') }}:</strong> {{ str_replace('_', ' ', (string) $record->tenant?->industryOnboardingSetting?->industry ?? 'other') }}</p>
            <p class="text-gray-400">{{ __('Greplio never publishes automatically. Always review before posting to Google.') }}</p>
        </div>
    </div>
</div>
