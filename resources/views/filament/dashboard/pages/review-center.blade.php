<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $overview = $this->overview();
        $inbox = $this->inbox();
        $themes = $this->themes();
        $suggestions = $this->suggestions();
        $syncedAt = $this->lastSyncedAt();
    @endphp

    <div class="greplio-page">
        @if (! $location->isGoogleConnected())
            <section class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200">
                <p class="font-semibold">{{ __('Google is not connected yet.') }}</p>
                <p class="mt-1 text-sm">{{ __('Connect your Google Business Profile to synchronize reviews and prepare replies.') }}</p>
            </section>
        @endif

        @if ($syncedAt === null && $overview['total_imported'] === 0)
            <p class="greplio-supporting" role="status">{{ $location->isGoogleConnected() ? __('Review figures are not available yet: reviews have not been synchronized.') : __('Review figures are not available until Google is connected.') }}</p>
        @else
        <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" aria-label="{{ __('Review overview') }}">
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Imported reviews') }}</p>
                <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $overview['total_imported'] }}</p>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Needing a reply') }}</p>
                <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $overview['unanswered'] }}</p>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Waiting for approval') }}</p>
                <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $overview['awaiting_approval'] }}</p>
            </div>
            <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Need your attention') }}</p>
                <p class="mt-1 text-2xl font-semibold text-amber-600 dark:text-amber-400">{{ $overview['needs_attention'] }}</p>
            </div>
        </section>
        @endif

        @if ($this->canManage($location) && $location->isGoogleConnected())
            <section class="space-y-2" aria-label="{{ __('Synchronization') }}">
                <x-filament::button wire:click="syncReviews" color="gray" class="min-h-11">
                    {{ __('Synchronize reviews') }}
                </x-filament::button>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Read-only synchronization. It does not publish anything.') }}</p>
            </section>
        @endif

        @if (filled($themes['themes'] ?? []))
            <section class="space-y-3" aria-labelledby="review-themes">
                <h2 id="review-themes" class="greplio-section-title">{{ __('What customers keep mentioning') }}</h2>
                <div class="grid gap-3">
                    @foreach ($themes['themes'] as $theme)
                        <article wire:key="theme-{{ $loop->index }}" class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-filament::badge color="{{ $theme['sentiment'] === 'positive' ? 'success' : 'warning' }}">
                                    {{ $theme['sentiment'] === 'positive' ? __('Strength') : __('Complaint') }}
                                </x-filament::badge>
                                @if ($theme['recurring'])
                                    <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Mentioned :count times', ['count' => $theme['mentions']]) }}</span>
                                @endif
                            </div>
                            <p class="mt-2 font-semibold text-gray-950 dark:text-white">{{ $theme['theme'] }}</p>
                            @if ($theme['excerpt'])
                                <p class="mt-1 text-sm italic text-gray-600 dark:text-gray-400">“{{ $theme['excerpt'] }}”</p>
                            @endif
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($this->canManage($location) && $suggestions->isNotEmpty())
            <section class="space-y-3" aria-labelledby="review-content">
                <h2 id="review-content" class="greplio-section-title">{{ __('Useful posts from review themes') }}</h2>
                <div class="grid gap-3">
                    @foreach ($suggestions as $suggestion)
                        <article wire:key="suggestion-{{ $suggestion['key'] }}" class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $suggestion['topic'] }}</p>
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $suggestion['source_evidence'] }}</p>
                            <x-filament::button wire:click="generateContent('{{ $suggestion['key'] }}')" color="gray" size="sm" class="mt-3 min-h-11">
                                {{ __('Prepare post') }}
                            </x-filament::button>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        <section class="space-y-3" aria-labelledby="review-inbox">
            <h2 id="review-inbox" class="greplio-section-title">{{ __('Reviews') }}</h2>

            @if ($inbox->isEmpty())
                <p class="rounded-lg border border-gray-200 p-4 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                    {{ match (true) { $syncedAt !== null => __('Google returned no reviews when I last checked on :date.', ['date' => $syncedAt->isoFormat('LL')]), $this->importPending() => __('I am still importing your reviews from Google. Synchronize again in a few minutes.'), $location->isGoogleConnected() => __('I have not synchronized your reviews yet.'), default => __('Connect Google to see your reviews here.') } }}
                </p>
            @else
                <div class="grid gap-3">
                    @foreach ($inbox as $review)
                        <article wire:key="review-{{ $review->id }}" class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                            <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if ($review->rating !== null)
                                            <span class="font-semibold text-gray-950 dark:text-white">{{ $review->rating }}★</span>
                                        @endif
                                        <x-filament::badge color="{{ in_array($review->reply_status, ['approved', 'submitted', 'verified'], true) ? 'success' : ($review->attention_required ? 'warning' : 'gray') }}">
                                            {{ $this->replyStatusLabel($review->reply_status) }}
                                        </x-filament::badge>
                                        @if ($review->attention_required)
                                            <x-filament::badge color="danger">{{ $this->sensitivityLabel($review->sensitivity) }}</x-filament::badge>
                                        @endif
                                    </div>
                                    @if ($review->text)
                                        <p class="mt-2 whitespace-pre-line text-sm text-gray-700 dark:text-gray-300">{{ $review->text }}</p>
                                    @else
                                        <p class="mt-2 text-sm italic text-gray-500 dark:text-gray-400">{{ __('Rating only') }}</p>
                                    @endif
                                    @if ($review->review_created_at)
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $review->review_created_at->isoFormat('LL') }}</p>
                                    @endif
                                    @if ($review->owner_reply)
                                        <div class="mt-3 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                                            <p class="font-semibold text-gray-700 dark:text-gray-200">{{ __('Existing owner reply') }}</p>
                                            <p class="mt-1 text-gray-600 dark:text-gray-400">{{ $review->owner_reply }}</p>
                                        </div>
                                    @endif
                                    @if ($review->suggested_reply)
                                        <div class="mt-3 rounded-lg bg-primary-50 p-3 text-sm dark:bg-primary-500/10">
                                            <p class="font-semibold text-primary-700 dark:text-primary-300">{{ __('Prepared reply') }}</p>
                                            <p class="mt-1 text-gray-700 dark:text-gray-200">{{ $review->suggested_reply }}</p>
                                        </div>
                                    @endif
                                </div>

                                @if ($this->canManage($location))
                                    <div class="flex shrink-0 flex-col gap-2">
                                        @if (! $review->owner_reply && in_array($review->reply_status, ['unanswered', 'rejected', 'deferred', 'requires_information'], true))
                                            <x-filament::button wire:click="draftReply({{ $review->id }})" color="primary" size="sm" class="min-h-11">{{ __('Prepare reply') }}</x-filament::button>
                                        @endif
                                        @if (in_array($review->reply_status, ['awaiting_approval', 'approved', 'deferred'], true) && ! $review->owner_reply)
                                            <textarea wire:model="replyDrafts.{{ $review->id }}" rows="3" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900" placeholder="{{ __('Edit the reply…') }}">{{ $review->suggested_reply }}</textarea>
                                            <x-filament::button wire:click="editReply({{ $review->id }})" color="gray" size="sm" class="min-h-11">{{ __('Save edit') }}</x-filament::button>
                                        @endif
                                        @if ($review->reply_status === 'awaiting_approval')
                                            <x-filament::button wire:click="approveReply({{ $review->id }})" color="success" size="sm" class="min-h-11">{{ __('Approve reply') }}</x-filament::button>
                                        @endif
                                        @if (in_array($review->reply_status, ['awaiting_approval', 'approved'], true))
                                            <x-filament::button wire:click="rejectReply({{ $review->id }})" color="danger" size="sm" class="min-h-11">{{ __('Reject') }}</x-filament::button>
                                            <x-filament::button wire:click="deferReply({{ $review->id }})" color="gray" size="sm" class="min-h-11">{{ __('Later') }}</x-filament::button>
                                        @endif
                                        @if ($review->reply_status === 'approved')
                                            <x-filament::button wire:click="submitReply({{ $review->id }})" color="gray" size="sm" class="min-h-11">{{ __('Preview publishing') }}</x-filament::button>
                                        @endif
                                        @if ($review->attention_required && $review->reply_status !== 'manual_handling')
                                            <x-filament::button wire:click="markManual({{ $review->id }})" color="warning" size="sm" class="min-h-11">{{ __('Manual handling') }}</x-filament::button>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        @if ($this->submissionPreview)
            <section class="space-y-2 rounded-xl border border-gray-200 p-4 dark:border-white/10" aria-labelledby="reply-preview">
                <h2 id="reply-preview" class="greplio-section-title">{{ __('Reply publishing preview') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('This is the exact payload Greplio would submit when an authorized destination is enabled. Nothing was sent.') }}</p>
                <pre class="overflow-x-auto rounded-lg bg-gray-100 p-3 text-xs text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ json_encode($this->submissionPreview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            </section>
        @endif
    </div>
</x-filament-panels::page>
