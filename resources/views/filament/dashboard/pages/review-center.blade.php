<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $overview = $this->overview();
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

        <section class="space-y-3" aria-labelledby="review-inbox">
            <h2 id="review-inbox" class="greplio-section-title">{{ __('Reviews') }}</h2>
            {{ $this->table }}
        </section>

        @if (($themes['status'] ?? null) === 'not_analyzed' && $this->canManage($location))
            <section class="space-y-2" aria-label="{{ __('Review themes') }}">
                <p class="greplio-supporting">{{ __('I can read your reviews and list what customers keep mentioning.') }}</p>
                <x-filament::button wire:click="analyzeThemes" wire:loading.attr="disabled" wire:target="analyzeThemes" color="gray" icon="heroicon-o-sparkles" class="min-h-11">{{ __('Find recurring themes') }}</x-filament::button>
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

        @if ($this->submissionPreview)
            <section class="space-y-2 rounded-xl border border-gray-200 p-4 dark:border-white/10" aria-labelledby="reply-preview">
                <h2 id="reply-preview" class="greplio-section-title">{{ __('Reply publishing preview') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('This is the exact payload Greplio would submit when an authorized destination is enabled. Nothing was sent.') }}</p>
                <pre class="overflow-x-auto rounded-lg bg-gray-100 p-3 text-xs text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ json_encode($this->submissionPreview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            </section>
        @endif
    </div>
</x-filament-panels::page>
