<x-filament-panels::page>
    @php
        $twin = $this->twin();
        $sync = $twin['synchronization'];
        $admin = auth()->user()->isAdmin();
        $when = fn (?string $value): string => $this->when($value);
        $list = 'divide-y divide-gray-200 dark:divide-white/10';
    @endphp

    <div class="greplio-page" x-data x-init="$wire.timezone === Intl.DateTimeFormat().resolvedOptions().timeZone || $wire.set('timezone', Intl.DateTimeFormat().resolvedOptions().timeZone)" @if ($sync['pending_tasks'] !== []) wire:poll.15s @endif>
        <x-filament::tabs :label="__('Business Twin views')">
            @foreach (\App\Filament\Dashboard\Pages\Location\BusinessTwin::TABS as $key => $label)
                <x-filament::tabs.item :active="$tab === $key" wire:click="$set('tab', '{{ $key }}')">{{ __($label) }}</x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>

        @if ($tab === 'overview')
            <x-greplio.section :title="$this->business()->google_location_name ?: $this->business()->name">
                <dl class="{{ $list }}">
                    @foreach ([
                        __('Verified identity') => $twin['identity']['match_status'] === 'matched' ? __('Matched by :method', ['method' => str_replace('_', ' ', (string) $twin['identity']['match_method'])]) : __('Not verified yet'),
                        __('Google connection') => $this->status($twin['authorized_management']['connection_status']),
                        __('Business Twin') => $this->status($twin['state']),
                        __('Version') => $twin['revision'] ?? __('None yet'),
                        __('Last profile update') => $when($sync['latest_successes']['public_profile']['completed_at'] ?? null),
                        __('Last review update') => $when($sync['latest_successes']['public_reviews']['completed_at'] ?? null),
                        __('Reviews collected') => match (true) {
                            ! isset($twin['public_reviews']['distinct_count']) => __('Not yet'),
                            $twin['public_reviews']['coverage'] === 'unknown' => __(':count received. The total number of reviews is not known.', ['count' => $twin['public_reviews']['distinct_count']]),
                            default => __(':count of up to :requested (:coverage)', ['count' => $twin['public_reviews']['distinct_count'], 'requested' => $twin['public_reviews']['requested_count'], 'coverage' => $twin['public_reviews']['coverage']]),
                        },
                        __('Last AI analysis') => $when($twin['intelligence']['generated_at'] ?? null),
                        __('Next scheduled collection') => $this->nextCollection() ? $when($this->nextCollection()) : __('None'),
                        __('Outstanding tasks') => count($sync['pending_tasks']),
                        __('Research market') => collect([
                            data_get($twin, 'business_context.market.locality'),
                            data_get($twin, 'business_context.market.country'),
                        ])->filter()->implode(', ') ?: __('Not resolved yet'),
                        __('Search language') => strtoupper((string) (data_get($twin, 'business_context.market.language') ?: __('none'))),
                        __('Category identity') => data_get($twin, 'business_context.categories.canonical.primary.canonical_id')
                            ?: data_get($twin, 'business_context.categories.canonical.primary.original_label')
                            ?: __('Unresolved'),
                        __('Category label') => data_get($twin, 'business_context.categories.canonical.primary.localized_label')
                            ?: data_get($twin, 'business_context.categories.canonical.primary.original_label')
                            ?: __('Unresolved'),
                    ] as $label => $value)
                        <div class="flex flex-wrap justify-between gap-x-4 py-2">
                            <dt class="greplio-supporting">{{ $label }}</dt>
                            <dd class="greplio-body break-words">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            </x-greplio.section>
            <x-greplio.section :title="__('Services you offer')">
                @livewire(\App\Livewire\ServiceInventory::class, ['locationId' => (int) $this->business()->id], key('service-inventory'))
            </x-greplio.section>
            <x-greplio.section :title="__('Latest successful observations')">
                <ul class="{{ $list }}">
                    @forelse ($sync['latest_successes'] as $operation => $success)
                        <li class="flex flex-wrap justify-between gap-x-4 py-2 greplio-body"><span>{{ $this->operation($operation) }}</span><span>{{ $when($success['completed_at']) }}</span></li>
                    @empty
                        <li class="greplio-body py-2">{{ __('Nothing has succeeded yet.') }}</li>
                    @endforelse
                </ul>
            </x-greplio.section>
            <x-greplio.section :title="__('Latest attempts')">
                <ul class="{{ $list }}">
                    @forelse ($sync['latest_attempts'] as $operation => $attempt)
                        <li class="flex flex-wrap justify-between gap-x-4 py-2 greplio-body"><span>{{ $this->operation($operation) }}</span><span>{{ $this->status($attempt['status']) }}, {{ $when($attempt['requested_at']) }}</span></li>
                    @empty
                        <li class="greplio-body py-2">{{ __('I have not collected anything for this business yet.') }}</li>
                    @endforelse
                </ul>
            </x-greplio.section>
        @elseif ($tab === 'json')
            @php
                // Decoding turned empty objects into lists; the contract has them as objects.
                $export = $twin;
                $export['owner_confirmed'] = (object) $export['owner_confirmed'];
                foreach (['latest_attempts', 'latest_successes'] as $key) {
                    $export['synchronization'][$key] = (object) $export['synchronization'][$key];
                }
                $json = json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            @endphp
            <x-greplio.section :title="__('Normalized data')">
                <div x-data="{ copied: false }">
                    <x-filament::button color="gray" icon="heroicon-o-clipboard" x-on:click="navigator.clipboard.writeText($refs.json.textContent).then(() => copied = true)">
                        <span x-show="! copied">{{ __('Copy JSON') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span>
                    </x-filament::button>
                    <pre x-ref="json" tabindex="0" aria-label="{{ __('Business Twin JSON') }}" class="mt-3 max-h-[32rem] overflow-auto whitespace-pre-wrap break-words text-xs text-gray-800 dark:text-gray-200">{{ $json }}</pre>
                </div>
            </x-greplio.section>
            @php
                // Supplier responses as received are internal diagnostics.
                $originals = $admin ? $this->originals() : [];
                $sections = ($admin ? [
                    __('Original public listing response') => $originals['public_profile'],
                    __('Original public review response') => $originals['public_reviews'],
                    __('Field mapping coverage') => $this->mapping() ?: null,
                ] : []) + [
                    __('Effective business context used by AI') => $twin['business_context'],
                    __('Evidence, source and state of each fact') => $twin['business_context']['provenance'],
                    __('Connected profile response (normalized copy)') => $this->authorized() ?: null,
                    __('AI analysis output') => ($twin['intelligence']['state'] ?? null) === 'completed' ? $twin['intelligence'] : null,
                    __('Source and freshness') => ['field_provenance' => $twin['field_provenance'], 'data_quality' => $twin['data_quality'], 'synchronization' => $twin['synchronization']],
                ];
            @endphp
            <x-greplio.section :title="__('Source data')">
                <div class="{{ $list }}">
                    @foreach ($sections as $title => $payload)
                        <details class="py-2" wire:key="source-{{ $loop->index }}" x-data="{ copied: false }">
                            <summary class="greplio-body cursor-pointer py-1 font-semibold">{{ $title }}</summary>
                            @if ($payload === null)
                                <p class="greplio-supporting">{{ __('Nothing kept for this yet.') }}</p>
                            @else
                                <x-filament::button color="gray" icon="heroicon-o-clipboard" x-on:click="navigator.clipboard.writeText($refs.body.textContent).then(() => copied = true)">
                                    <span x-show="! copied">{{ __('Copy JSON') }}</span><span x-show="copied" x-cloak>{{ __('Copied') }}</span>
                                </x-filament::button>
                                <pre x-ref="body" tabindex="0" aria-label="{{ $title }}" class="mt-2 max-h-[32rem] overflow-auto whitespace-pre-wrap break-words text-xs text-gray-800 dark:text-gray-200">{{ json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                            @endif
                        </details>
                    @endforeach
                </div>
            </x-greplio.section>
        @elseif ($tab === 'public')
            @php($listing = $twin['public_profile'])
            @php($view = $twin['business_context'])
            <x-greplio.section :title="__('Public listing')" :note="__('Observed: :when', ['when' => $when($listing['observed_at'])])">
                <dl class="{{ $list }}">
                    @forelse ($twin['field_provenance'] === [] ? [] : [
                        __('Name') => data_get($listing, 'name'),
                        __('Description') => data_get($listing, 'description'),
                        __('Primary category') => data_get($listing, 'categories.primary'),
                        __('Other categories') => implode(', ', (array) data_get($listing, 'categories.additional', [])) ?: null,
                        __('Phone') => data_get($listing, 'contact.phone'),
                        __('Website') => data_get($listing, 'contact.website'),
                        __('Booking link') => data_get($listing, 'contact.booking_url'),
                        __('Address') => data_get($listing, 'location.address'),
                        __('Rating') => data_get($listing, 'reputation.rating'),
                        __('Total reviews') => data_get($listing, 'reputation.review_total'),
                        __('Photos') => data_get($listing, 'media.photo_count'),
                    ] as $label => $value)
                        <div class="py-2">
                            <dt class="greplio-supporting">{{ $label }}</dt>
                            <dd class="greplio-body break-words">{{ $this->show($value) }}</dd>
                        </div>
                    @empty
                        <div class="greplio-body py-2">{{ __('No public listing collected yet.') }}</div>
                    @endforelse
                    @foreach ($this->hours($view['operations']['public_hours']) as $day => $hours)
                        <div class="flex flex-wrap justify-between gap-x-4 py-2"><dt class="greplio-supporting">{{ $day }}</dt><dd class="greplio-body">{{ $hours }}</dd></div>
                    @endforeach
                </dl>
            </x-greplio.section>
            <x-greplio.section :title="__('Changes between versions')">
                <ul class="{{ $list }}">
                    @forelse ($this->versions() as $version)
                        <li class="py-2 greplio-body break-words">
                            <p class="font-semibold">{{ __('Version :number', ['number' => $version->version]) }}, {{ $when($version->created_at->toIso8601String()) }}</p>
                            @forelse (array_slice((array) $version->changes, 0, 20) as $change)
                                <p class="greplio-supporting">{{ str_replace(['.', '_'], ' ', $change['type']) }}@isset($change['observed']): {{ \Illuminate\Support\Str::limit($this->show($change['previous']), 80) }} → {{ \Illuminate\Support\Str::limit($this->show($change['observed']), 80) }}@endisset</p>
                            @empty
                                <p class="greplio-supporting">{{ __('First collection') }}</p>
                            @endforelse
                        </li>
                    @empty
                        <li class="greplio-body py-2">{{ __('No versions yet.') }}</li>
                    @endforelse
                </ul>
            </x-greplio.section>
        @elseif ($tab === 'ai')
            <x-greplio.section :title="__('AI runs')">
                <ul class="{{ $list }}">
                    @forelse ($this->aiRuns() as $execution)
                        <li class="py-2" wire:key="ai-{{ $execution->id }}">
                            <p class="greplio-body font-semibold">{{ __(ucfirst(str_replace('_', ' ', $execution->operation))) }}: {{ $this->status($execution->status) }}</p>
                            <p class="greplio-supporting break-words">{{ __(':model, prompt version :version, :when', ['model' => $execution->model, 'version' => data_get($execution->input_summary, 'prompt_version') ?? '-', 'when' => $when($execution->created_at->toIso8601String())]) }}</p>
                            <p class="greplio-supporting break-words">{{ __(':input input and :output output tokens', ['input' => $execution->input_tokens ?? 0, 'output' => $execution->output_tokens ?? 0]) }}@if ($admin && $execution->estimated_cost !== null), {{ __('estimated cost $:cost', ['cost' => number_format((float) $execution->estimated_cost, 5)]) }}@endif @if (data_get($execution->input_summary, 'evidence_revision')), {{ __('evidence :revision', ['revision' => substr((string) data_get($execution->input_summary, 'evidence_revision'), 0, 8)]) }}@endif</p>
                            @if ($execution->error_category)
                                <p class="greplio-supporting">{{ str_replace('_', ' ', $execution->error_category) }}</p>
                            @endif
                        </li>
                    @empty
                        <li class="greplio-body py-2">{{ __('No AI runs recorded yet.') }}</li>
                    @endforelse
                </ul>
                <p class="greplio-supporting">{{ __('An analysis that was kept because nothing changed is listed under Pull history.') }}</p>
            </x-greplio.section>
        @elseif ($tab === 'authorized')
            @php($profile = $this->authorized())
            <x-greplio.section :title="__('Connected profile')" :note="__('Read from your own Google Business Profile. Configured services are yours; category suggestions are not.')">
                <dl class="{{ $list }}">
                    @forelse ($profile === [] ? [] : [
                        __('Name') => $profile['business_name'] ?? null,
                        __('Description') => $profile['description'] ?? null,
                        __('Primary category') => data_get($profile, 'primary_category.displayName'),
                        __('Other categories') => collect($profile['secondary_categories'] ?? [])->pluck('displayName')->implode(', '),
                        __('Configured services') => count($profile['service_items'] ?? []),
                        __('Services suggested for the category') => count(data_get($profile, 'primary_category.serviceTypes', [])),
                        __('Phone') => $profile['primary_phone'] ?? null,
                        __('Website') => $profile['website'] ?? null,
                        __('Attributes') => count($profile['current_attributes'] ?? []),
                        __('Photos and videos') => $profile['media_count'] ?? null,
                        __('Action links') => count($profile['place_actions'] ?? []),
                        __('Search keywords') => count($profile['search_keywords'] ?? []),
                    ] as $label => $value)
                        <div class="py-2">
                            <dt class="greplio-supporting">{{ $label }}</dt>
                            <dd class="greplio-body break-words">{{ \Illuminate\Support\Str::limit($this->show($value), 300) }}</dd>
                        </div>
                    @empty
                        <div class="greplio-body py-2">{{ __('I am not holding a connected profile right now.') }}</div>
                    @endforelse
                    @foreach ($this->hours($twin['business_context']['operations']['regular_hours']) as $day => $hours)
                        <div class="flex flex-wrap justify-between gap-x-4 py-2"><dt class="greplio-supporting">{{ $day }}</dt><dd class="greplio-body">{{ $hours }}</dd></div>
                    @endforeach
                </dl>
            </x-greplio.section>
        @elseif ($tab === 'reviews')
            @php($reviews = $this->latestReviews())
            <x-greplio.section :title="__('Latest reviews')" :note="__(':count held, sample :coverage. Reply to reviews from the Reviews screen.', ['count' => $reviews->count(), 'coverage' => $twin['public_reviews']['coverage']])">
                <ul class="{{ $list }}">
                    @forelse ($reviews as $review)
                        <li class="py-2" wire:key="review-{{ $review->id }}">
                            <p class="greplio-body font-semibold">{{ $review->rating === null ? __('No rating') : __(':stars of 5', ['stars' => $review->rating]) }}, {{ $review->published_at?->isoFormat('ll') ?? __('Date not returned') }}</p>
                            <p class="greplio-body break-words">{{ $review->review_text ?: __('Rating only') }}</p>
                            @if ($review->original_language)
                                <p class="greplio-supporting">{{ __('Original language: :language', ['language' => $review->original_language]) }}</p>
                            @endif
                            @if ($review->owner_reply)
                                <p class="greplio-supporting break-words">{{ __('Your reply (:date): :reply', ['date' => $review->owner_replied_at?->isoFormat('ll') ?? __('date not returned'), 'reply' => $review->owner_reply]) }}</p>
                            @endif
                            <p class="greplio-supporting">{{ __('Public listing, collected :when', ['when' => $when($review->observed_at->toIso8601String())]) }}</p>
                        </li>
                    @empty
                        <li class="greplio-body py-2">{{ __('No public reviews collected yet.') }}</li>
                    @endforelse
                </ul>
            </x-greplio.section>
        @else
            @php($runs = $tab === 'tasks' ? $this->runs()->where('source', 'dataforseo') : $this->runs())
            <x-greplio.section :title="$tab === 'tasks' ? __('Provider tasks') : __('Pull history')">
                @php($costs = $this->costs())
                <ul class="{{ $list }}">
                    @forelse ($runs as $run)
                        <li class="py-2" wire:key="run-{{ $run->id }}">
                            <p class="greplio-body font-semibold">{{ $this->operation($run->operation) }}: {{ $this->status($run->status) }}@if ($run->status === 'completed' && $run->changed === false), {{ __('no changes') }}@endif</p>
                            <p class="greplio-supporting">{{ __('Started :start, finished :end', ['start' => $when($run->requested_at->toIso8601String()), 'end' => $when($run->completed_at?->toIso8601String())]) }}@if ($this->duration($run)), {{ $this->duration($run) }}@endif</p>
                            @if ($tab === 'history')
                                <p class="greplio-supporting">{{ __(':trigger pull. Records: :count. Version: :version. Changed: :changed', ['trigger' => ucfirst($run->trigger), 'count' => $run->persisted_count ?? __('none'), 'version' => $run->version ?? __('none'), 'changed' => $run->changed === null ? __('not applicable') : ($run->changed ? __('yes') : __('no'))]) }}</p>
                            @else
                                <p class="greplio-supporting break-words">{{ __('Attempts: :attempts. Returned: :returned. Next check: :next', ['attempts' => $run->attempts, 'returned' => $run->returned_count ?? __('none'), 'next' => $when($run->next_retry_at?->toIso8601String())]) }}</p>
                                @if ($admin && $run->provider_task_id && $run->source !== 'greplio')
                                    <p class="greplio-supporting break-words">{{ __('Task :id, status :code', ['id' => $run->provider_task_id, 'code' => $run->provider_status_code ?? '-']) }}</p>
                                @endif
                            @endif
                            @if ($run->requested_count || isset($costs[$run->provider_task_id]))
                                <p class="greplio-supporting">@if ($run->requested_count){{ __('Asked for :asked reviews, received :returned.', ['asked' => $run->requested_count, 'returned' => $run->returned_count ?? __('none')]) }}@endif @isset($costs[$run->provider_task_id]) @if ($admin){{ __('Cost: $:cost', ['cost' => number_format($costs[$run->provider_task_id], 5)]) }}@endif @endisset</p>
                            @endif
                            @if ($run->error)
                                <p class="greplio-supporting break-words">{{ ['provider_paused' => __('Collection is paused by the Greplio administrator.'), 'identity_unresolved' => __('I could not verify which public listing is yours.'), 'geography_unknown' => __('I do not know which country this business is in.'), 'identity_mismatch' => __('The listing returned did not match your business, so I did not use it.'), 'provider_not_configured' => __('Public collection is not set up yet.'), 'evidence_unchanged' => __('Nothing changed since the last analysis, so I kept it.'), 'already_analysed_today' => __('Already analysed today.'), 'review_total_unknown' => __('No total was returned, so I do not know how many reviews exist.'), 'monthly_import_allowance_used' => __('This month\'s review import allowance is used up.'), 'rate_limited' => __('Google asked me to wait. I will try again.')][$run->error] ?? str_replace('_', ' ', $run->error) }}</p>
                            @endif
                        </li>
                    @empty
                        <li class="greplio-body py-2">{{ __('Nothing here yet.') }}</li>
                    @endforelse
                </ul>
            </x-greplio.section>
        @endif
    </div>
</x-filament-panels::page>
