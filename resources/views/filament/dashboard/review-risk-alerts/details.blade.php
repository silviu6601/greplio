@php
    $reviewTextClasses = $reviewTextMuted
        ? 'rounded-2xl bg-gray-50 px-4 py-3 text-sm text-gray-500 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-400 dark:ring-white/10'
        : 'rounded-2xl bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-950 ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-gray-100 dark:ring-white/10';
@endphp

<div class="space-y-6">
    <section class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-white/5">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Customer review') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Full customer feedback for this risky review.') }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <span class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset
                    @class([
                        'bg-red-50 text-red-700 ring-red-600/20 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/30' => $statusColor === 'danger',
                        'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30' => $statusColor === 'warning',
                        'bg-gray-50 text-gray-700 ring-gray-600/20 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10' => $statusColor === 'gray',
                    ])">
                    {{ $statusLabel }}
                </span>
                <span class="inline-flex items-center rounded-md px-2 py-1 text-xs font-medium ring-1 ring-inset
                    @class([
                        'bg-red-50 text-red-700 ring-red-600/20 dark:bg-red-500/10 dark:text-red-300 dark:ring-red-500/30' => $highestSeverityColor === 'danger',
                        'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-300 dark:ring-amber-500/30' => $highestSeverityColor === 'warning',
                        'bg-gray-50 text-gray-700 ring-gray-600/20 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10' => $highestSeverityColor === 'gray',
                    ])">
                    {{ __('Priority') }}: {{ $highestSeverityLabel }}
                </span>
            </div>
        </div>

        <div class="mt-4 grid gap-3 md:grid-cols-3">
            @foreach ($customerReviewRows as $row)
                <div class="rounded-xl bg-gray-50 px-4 py-3 dark:bg-white/5">
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $row['label'] }}</div>
                    <div class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ $row['value'] }}</div>
                </div>
            @endforeach
        </div>

        <div class="mt-4 {{ $reviewTextClasses }}">
            {!! nl2br(e($reviewText)) !!}
        </div>

        <div class="mt-4 text-sm text-gray-600 dark:text-gray-300">
            @if ($originalReviewUrl)
                <a href="{{ $originalReviewUrl }}" target="_blank" rel="noopener noreferrer" class="font-medium text-primary-600 hover:text-primary-500 dark:text-primary-400">
                    {{ __('Open Original Review') }}
                </a>
            @else
                {{ __('Original review link unavailable') }}
            @endif
        </div>
    </section>

    <section class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-white/5">
        <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Why this was flagged') }}</h3>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Issue badges are grouped by review so the team can triage one customer story at a time.') }}</p>

        @if ($issues === [])
            <div class="mt-4 rounded-xl border border-dashed border-gray-300 px-4 py-3 text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">
                {{ __('No issue details are available.') }}
            </div>
        @else
            <div class="mt-4 space-y-3">
                @foreach ($issues as $issue)
                    <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center rounded-md bg-white px-2 py-1 text-xs font-medium text-gray-700 ring-1 ring-inset ring-gray-200 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10">
                                {{ $issue['category'] }}
                            </span>
                            <span class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                {{ __('Severity') }}: {{ $issue['severity'] }}
                            </span>
                        </div>
                        <p class="mt-3 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $issue['why'] }}</p>
                    </div>
                @endforeach
            </div>
        @endif

        @if ($matchedKeywords !== [])
            <div class="mt-4 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-500/20">
                {{ __('Matched keyword') }}: {{ implode(', ', $matchedKeywords) }}
            </div>
        @endif
    </section>

    <section class="grid gap-4 xl:grid-cols-2">
        <div class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-white/5">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Recommended next step') }}</h3>
            <div class="mt-3 flex flex-wrap items-center gap-2">
                <span class="inline-flex items-center rounded-md bg-primary-50 px-2 py-1 text-xs font-medium text-primary-700 ring-1 ring-inset ring-primary-200 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20">
                    {{ $recommendedAction }}
                </span>
                <span class="inline-flex items-center rounded-md bg-gray-50 px-2 py-1 text-xs font-medium text-gray-700 ring-1 ring-inset ring-gray-200 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10">
                    {{ $statusLabel }}
                </span>
            </div>
            <p class="mt-3 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $recommendedActionGuidance }}</p>
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Use the actions below to mark this review handled, dismiss it, or check reportability when needed.') }}</p>
        </div>

        <div class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-white/10 dark:bg-white/5">
            <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Related context') }}</h3>
            <div class="mt-3 space-y-4 text-sm text-gray-600 dark:text-gray-300">
                <div>
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Reportability status') }}</div>
                    <div class="mt-1">{{ $reportabilityStatus }}</div>
                </div>

                <div>
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Suggested reply') }}</div>
                    <div class="mt-1 leading-6">{{ $suggestedReply ?: '-' }}</div>
                </div>

                <div>
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Owner reply') }}</div>
                    <div class="mt-1 leading-6">{{ $ownerReply ?: '-' }}</div>
                </div>
            </div>
        </div>
    </section>
</div>
