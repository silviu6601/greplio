<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $topics = $this->topics();
        $generation = $this->currentGeneration();
    @endphp

    <div class="greplio-page">
        @if ($generation?->status === 'pending')
            <p class="greplio-card text-sm text-gray-700 dark:text-gray-300" role="status">
                {{ __('I am preparing this week’s post from your confirmed business information. It will stay private for your review.') }}
            </p>
        @elseif ($generation?->status === 'failed')
            <p class="greplio-card text-sm text-gray-700 dark:text-gray-300" role="status">
                {{ __('I could not prepare a post this time. I will try again, and nothing was published.') }}
            </p>
        @endif

        <section class="space-y-3" aria-labelledby="content-items">
            <h2 id="content-items" class="greplio-section-title">{{ __('Your content queue') }}</h2>
            {{ $this->table }}
        </section>

        <section class="space-y-3" aria-labelledby="content-topics">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 id="content-topics" class="greplio-section-title">{{ __('Recommended next topics') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('External publishing is not available yet, so nothing can leave Greplio.') }}</p>
            </div>

            @if ($topics->isEmpty())
                <p class="greplio-card text-sm text-gray-600 dark:text-gray-400">
                    {{ __('I do not have a confident content topic for this business yet. I will keep collecting evidence before I write anything.') }}
                </p>
            @else
                <div class="greplio-card greplio-list">
                    @foreach ($topics as $topic)
                        <article wire:key="topic-{{ $topic['opportunity_id'] ?? $topic['related_service'] }}-{{ $loop->index }}">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div class="min-w-0">
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ $topic['topic'] }}</p>
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $topic['purpose'] }}</p>
                                    @if ($topic['related_service'])
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Service') }}: {{ $topic['related_service'] }}</p>
                                    @endif
                                    @if ($topic['customer_reason'] ?? null)
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $topic['customer_reason'] }}</p>
                                    @endif
                                </div>

                                @if ($this->canManage($location) && ($topic['has_draft'] ?? false))
                                    <x-filament::badge color="gray">
                                        {{ __('Draft saved — see your content queue') }}
                                    </x-filament::badge>
                                @elseif ($this->canManage($location))
                                    <x-filament::button
                                        wire:click="generate({{ $topic['opportunity_id'] ?? 'null' }})"
                                        color="primary"
                                        size="sm"
                                        class="min-h-11 shrink-0"
                                    >
                                        {{ __('Prepare post') }}
                                    </x-filament::button>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        @if ($this->dryRun)
            <section class="space-y-2 greplio-card" aria-labelledby="dry-run">
                <h2 id="dry-run" class="greplio-section-title">{{ __('Publishing preview') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('This is the exact payload Greplio would submit if a publishing provider were available. Nothing was sent.') }}</p>
                <pre class="overflow-x-auto rounded-lg bg-gray-100 p-3 text-xs text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ json_encode($this->dryRun, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            </section>
        @endif

        @if ($this->photoRequests()->isNotEmpty())
            <section class="space-y-3" aria-labelledby="photo-requests">
                <h2 id="photo-requests" class="greplio-section-title">{{ __('Photograph requests') }}</h2>
                @foreach ($this->photoRequests() as $photoRequest)
                    <div wire:key="photo-{{ $photoRequest->id }}" class="flex flex-wrap items-center justify-between gap-3 greplio-card p-3">
                        <div class="min-w-0">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $photoRequest->request_text }}</p>
                            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ $photoRequest->status }}
                                @if ($photoRequest->expires_at) · {{ __('expires') }} {{ $photoRequest->expires_at->isoFormat('LLL') }} @endif
                                @if ($photoRequest->original_name) · {{ $photoRequest->original_name }} @endif
                            </p>
                            @if ($photoRequest->status === 'pending')
                                <p class="mt-1 break-all text-xs text-gray-500 dark:text-gray-400">{{ route('photo.upload', ['photo' => $photoRequest->uuid]) }}</p>
                            @endif
                        </div>
                        @if ($photoRequest->status === 'uploaded' && $this->canManage($location))
                            <div class="flex flex-wrap gap-2">
                                <x-filament::button wire:click="approvePhoto({{ $photoRequest->id }})" color="primary" size="sm" class="min-h-11">{{ __('Approve photo') }}</x-filament::button>
                                <x-filament::button wire:click="rejectPhoto({{ $photoRequest->id }})" color="danger" size="sm" class="min-h-11">{{ __('Reject photo') }}</x-filament::button>
                            </div>
                        @endif
                        @if ($photoRequest->status === 'approved')
                            <img src="{{ route('photo.preview', ['photo' => $photoRequest->id]) }}" alt="{{ __('Approved photograph') }}" class="h-20 w-20 rounded-lg object-cover">
                        @endif
                    </div>
                @endforeach
            </section>
        @endif
    </div>
</x-filament-panels::page>
