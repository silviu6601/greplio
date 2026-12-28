<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $topics = $this->topics();
        $items = $this->items();
    @endphp

    <div class="greplio-focused-flow">
        <header class="space-y-2">
            <p class="greplio-supporting">{{ $location->name }}</p>
            <h1 class="greplio-page-title">{{ __('Posts & Calendar') }}</h1>
            <p class="greplio-body">
                {{ __("I choose useful things to communicate from what I've learned about this business. Every draft stays private until you review it.") }}
            </p>
        </header>

        <section class="space-y-3" aria-labelledby="content-topics">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 id="content-topics" class="greplio-section-title">{{ __('Recommended next topics') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('External publishing is not available yet, so nothing can leave Greplio.') }}</p>
            </div>

            @if ($topics->isEmpty())
                <p class="rounded-lg border border-gray-200 p-4 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                    {{ __('I do not have a confident content topic for this business yet. I will keep collecting evidence before I write anything.') }}
                </p>
            @else
                <div class="grid gap-3">
                    @foreach ($topics as $topic)
                        <article wire:key="topic-{{ $topic['opportunity_id'] ?? $topic['related_service'] }}-{{ $loop->index }}" class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div class="min-w-0">
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ $topic['topic'] }}</p>
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $topic['purpose'] }}</p>
                                    @if ($topic['related_service'])
                                        <p class="mt-1 text-xs text-gray-500">{{ __('Service') }}: {{ $topic['related_service'] }}</p>
                                    @endif
                                    @if ($topic['demand_evidence'])
                                        <p class="mt-1 text-xs text-gray-500">{{ $topic['demand_evidence'] }}</p>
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

        @if ($this->canManage($location))
            <section class="space-y-3" aria-labelledby="content-article">
                <h2 id="content-article" class="greplio-section-title">{{ __('Website article') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('Give me a genuine customer question, and I will prepare a substantive article draft you can copy to your website.') }}</p>
                <div class="grid gap-2 sm:grid-cols-2">
                    <input wire:model="articleTopic" type="text" placeholder="{{ __('Article topic, e.g. How often should a water heater be serviced?') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                    <input wire:model="articleService" type="text" placeholder="{{ __('Related service (optional)') }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                </div>
                <x-filament::button wire:click="generateArticle" color="gray" class="min-h-11">
                    {{ __('Prepare article') }}
                </x-filament::button>
            </section>

            <section class="space-y-3" aria-labelledby="content-offer-event">
                <h2 id="content-offer-event" class="greplio-section-title">{{ __('Offer and event') }}</h2>
                <details class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                    <summary class="cursor-pointer font-semibold">{{ __('I have a real offer') }}</summary>
                    <div class="mt-3 grid gap-2">
                        <input wire:model="offerInput.title" type="text" placeholder="{{ __('Offer title') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                        <textarea wire:model="offerInput.description" rows="3" placeholder="{{ __('Offer description') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900"></textarea>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <input wire:model="offerInput.start_date" type="date" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                            <input wire:model="offerInput.end_date" type="date" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                        </div>
                        <input wire:model="offerInput.terms" type="text" placeholder="{{ __('Terms and conditions') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                        <x-filament::button wire:click="prepareOffer" color="gray" class="min-h-11">{{ __('Save offer for review') }}</x-filament::button>
                    </div>
                </details>
                <details class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                    <summary class="cursor-pointer font-semibold">{{ __('I have a real event') }}</summary>
                    <div class="mt-3 grid gap-2">
                        <input wire:model="eventInput.title" type="text" placeholder="{{ __('Event name') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                        <textarea wire:model="eventInput.description" rows="3" placeholder="{{ __('Event description') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900"></textarea>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <input wire:model="eventInput.start_at" type="datetime-local" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                            <input wire:model="eventInput.end_at" type="datetime-local" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                        </div>
                        <input wire:model="eventInput.timezone" type="text" placeholder="{{ __('Timezone, e.g. America/Chicago') }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-white/10 dark:bg-gray-900">
                        <x-filament::button wire:click="prepareEvent" color="gray" class="min-h-11">{{ __('Save event for review') }}</x-filament::button>
                    </div>
                </details>
            </section>
        @endif

        <section class="space-y-3" aria-labelledby="content-items">
            <h2 id="content-items" class="greplio-section-title">{{ __('Your content queue') }}</h2>

            @if ($items->isEmpty())
                <p class="rounded-lg border border-gray-200 p-4 text-sm text-gray-600 dark:border-white/10 dark:text-gray-400">
                    {{ __('Nothing is here yet.') }}
                </p>
            @else
                <div class="grid gap-3">
                    @foreach ($items as $item)
                        <article wire:key="content-{{ $item->id }}" class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div class="min-w-0">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <x-filament::badge color="{{ $item->status === 'approved' || $item->status === 'scheduled' ? 'success' : ($item->status === 'rejected' || $item->status === 'failed' ? 'danger' : 'gray') }}">
                                            {{ $this->statusLabel($item->status) }}
                                        </x-filament::badge>
                                        <x-filament::badge color="info">{{ $this->contentTypeLabel($item->content_type) }}</x-filament::badge>
                                        @if ($item->related_service)
                                            <span class="text-xs text-gray-500">{{ $item->related_service }}</span>
                                        @endif
                                    </div>
                                    <p class="mt-2 font-semibold text-gray-950 dark:text-white">{{ $item->title }}</p>
                                    @if ($item->summary)
                                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ $item->summary }}</p>
                                    @endif
                                    @if ($item->body)
                                        <p class="mt-2 whitespace-pre-line rounded-lg bg-gray-50 p-3 text-sm text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ $item->body }}</p>
                                    @endif
                                    @if ($item->call_to_action)
                                        <p class="mt-2 text-sm font-medium text-primary-600 dark:text-primary-400">{{ $item->call_to_action }}</p>
                                    @endif
                                    @if ($item->media_request)
                                        <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">{{ __('Photo needed') }}: {{ data_get($item->media_request, 'request') }}</p>
                                        @if (data_get($item->media_request, 'upload_url'))
                                            <p class="mt-1 break-all text-xs text-gray-500">{{ __('Upload link') }}: {{ data_get($item->media_request, 'upload_url') }}</p>
                                        @endif
                                    @endif
                                    @if ($item->scheduled_for)
                                        <p class="mt-2 text-xs text-gray-500">{{ __('Scheduled for') }} {{ $item->scheduled_for->isoFormat('LLL') }}</p>
                                    @endif
                                </div>

                                @if ($this->canManage($location))
                                    <div class="flex flex-wrap gap-2">
                                        @if (in_array($item->status, ['draft', 'awaiting_approval', 'ready_for_review'], true))
                                            <x-filament::button wire:click="approve({{ $item->id }})" color="primary" size="sm" class="min-h-11">{{ __('Approve') }}</x-filament::button>
                                            <x-filament::button wire:click="reject({{ $item->id }})" color="danger" size="sm" class="min-h-11">{{ __('Reject') }}</x-filament::button>
                                        @endif
                                        @if ($item->status === 'approved')
                                            <div class="grid gap-2">
                                                <input wire:model="scheduleFor" type="datetime-local" class="rounded-lg border border-gray-300 px-2 py-1 text-sm dark:border-white/10 dark:bg-gray-900">
                                                <x-filament::button wire:click="schedule({{ $item->id }})" color="gray" size="sm" class="min-h-11">{{ __('Schedule') }}</x-filament::button>
                                            </div>
                                            <x-filament::button wire:click="showDryRun({{ $item->id }})" color="gray" size="sm" class="min-h-11">{{ __('Preview publish') }}</x-filament::button>
                                        @endif
                                        @if (in_array($item->status, ['awaiting_approval', 'approved', 'scheduled'], true))
                                            <x-filament::button wire:click="defer({{ $item->id }})" color="gray" size="sm" class="min-h-11">{{ __('Later') }}</x-filament::button>
                                        @endif
                                        @if (! in_array($item->status, ['cancelled', 'published', 'verified'], true))
                                            <x-filament::button wire:click="cancel({{ $item->id }})" color="gray" size="sm" class="min-h-11">{{ __('Cancel') }}</x-filament::button>
                                        @endif
                                        @if (in_array($item->content_type, ['gbp_post', 'educational_post', 'offer', 'event'], true))
                                            <div class="grid w-full gap-2">
                                                <input wire:model="photoRequestText" type="text" placeholder="{{ __('Photo request (optional)') }}" class="rounded-lg border border-gray-300 px-2 py-1 text-sm dark:border-white/10 dark:bg-gray-900">
                                                <x-filament::button wire:click="requestPhoto({{ $item->id }})" color="gray" size="sm" class="min-h-11">{{ __('Request photo') }}</x-filament::button>
                                            </div>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>

        @if ($this->dryRun)
            <section class="space-y-2 rounded-xl border border-gray-200 p-4 dark:border-white/10" aria-labelledby="dry-run">
                <h2 id="dry-run" class="greplio-section-title">{{ __('Publishing preview') }}</h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('This is the exact payload Greplio would submit if a publishing provider were available. Nothing was sent.') }}</p>
                <pre class="overflow-x-auto rounded-lg bg-gray-100 p-3 text-xs text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ json_encode($this->dryRun, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            </section>
        @endif

        @if ($this->photoRequests()->isNotEmpty())
            <section class="space-y-3" aria-labelledby="photo-requests">
                <h2 id="photo-requests" class="greplio-section-title">{{ __('Photograph requests') }}</h2>
                @foreach ($this->photoRequests() as $photoRequest)
                    <div wire:key="photo-{{ $photoRequest->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <div class="min-w-0">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $photoRequest->request_text }}</p>
                            <p class="mt-1 text-xs text-gray-500">
                                {{ $photoRequest->status }}
                                @if ($photoRequest->expires_at) · {{ __('expires') }} {{ $photoRequest->expires_at->isoFormat('LLL') }} @endif
                                @if ($photoRequest->original_name) · {{ $photoRequest->original_name }} @endif
                            </p>
                            @if ($photoRequest->status === 'pending')
                                <p class="mt-1 break-all text-xs text-gray-500">{{ route('photo.upload', ['photo' => $photoRequest->uuid]) }}</p>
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
