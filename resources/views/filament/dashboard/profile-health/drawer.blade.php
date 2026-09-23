{{--
    Step 35B — the Profile Health drawer.

    $primary is the single most useful task for this location; $secondary holds
    the grouped remaining work; history stays collapsed. No internal IDs,
    predicate keys, trust enums, prompt metadata or provider terms.
--}}
@php
    $primary = $primary ?? null;
    $secondary = $secondary ?? [];
    $history = $history ?? collect();
    $postHandoff = $post_handoff ?? null;
    /* Step 36B — canonical Local SEO health for this location. */
    $seoHealth = isset($location_id) && $location_id !== null
        ? app(\App\Services\LocalSeo\LocalSeoHealthService::class)->forLocation(
            \App\Models\Location::query()->find($location_id),
        )
        : null;
@endphp

<div class="space-y-4 text-sm">
    {{-- Profile summary --}}
    <div class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
        <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Profile summary') }}</p>
        <p class="mt-1 text-gray-950 dark:text-white">{{ $profile_summary !== '' ? $profile_summary : __('Google profile connected') }}</p>
        <p class="mt-1 text-gray-500 dark:text-gray-400">{{ __('Last checked') }}: {{ $last_checked }}</p>
    </div>

    {{-- Most important --}}
    @if ($primary !== null)
        <div class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Most important') }}</p>
            <p class="mt-1 font-semibold text-gray-950 dark:text-white">{{ $primary['action'] }}</p>
            <p class="mt-2 text-gray-700 dark:text-gray-200">{{ $primary['why'] }}</p>
            <p class="mt-2 text-gray-600 dark:text-gray-300">{{ $primary['greplio_status'] }}</p>

            @if ($primary['state'] === 'ready_for_you' && is_array($primary['prepared']))
                @php $prepared = $primary['prepared']; @endphp
                <div class="mt-3 rounded-lg bg-gray-50 px-3 py-3 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Greplio prepared') }}</p>

                    @if (($prepared['description'] ?? '') !== '')
                        <p class="mt-1 whitespace-pre-line text-gray-950 dark:text-white">{{ $prepared['description'] }}</p>
                    @endif

                    @if (($prepared['services'] ?? []) !== [])
                        <p class="mt-3 text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Services on your profile') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5 text-gray-700 dark:text-gray-200">
                            @foreach (array_slice($prepared['services'], 0, 8) as $service)
                                <li>{{ $service }}</li>
                            @endforeach
                        </ul>
                    @endif

                    @if (($prepared['attributes'] ?? []) !== [])
                        <p class="mt-3 text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Features on your profile') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5 text-gray-700 dark:text-gray-200">
                            @foreach (array_slice($prepared['attributes'], 0, 8) as $attribute)
                                <li>{{ $attribute }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            @if ($primary['owner_access_conditional'] ?? false)
                <p class="mt-2 text-gray-500 dark:text-gray-400">{{ __('If you already manage this profile, no action is needed.') }}</p>
            @endif
        </div>
    @endif

    {{-- How to fix --}}
    @if ($primary !== null && ($primary['steps'] ?? []) !== [])
        <div class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('How to fix') }}</p>
            <ol class="mt-1 list-decimal space-y-1 pl-5 text-gray-700 dark:text-gray-200">
                @foreach ($primary['steps'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        </div>
    @endif

    {{-- Google Posts handoff (never a Profile Health task) --}}
    @if ($postHandoff !== null)
        <div class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
            <p class="text-gray-700 dark:text-gray-200">{{ $postHandoff['message'] }}</p>
            <x-filament::link :href="\App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource::getUrl('index', panel: 'dashboard')" class="mt-1">
                {{ __('Open Google Posts') }}
            </x-filament::link>
        </div>
    @endif

    {{-- Secondary grouped tasks --}}
    @if ($secondary !== [])
        <div class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Other things to review') }}</p>

            <div class="mt-2 divide-y divide-gray-100 dark:divide-white/10">
                @foreach ($secondary as $task)
                    <details class="py-2">
                        <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2">
                            <span class="text-gray-950 dark:text-white">{{ $task['label'] }}</span>
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ $task['state_label'] }}</span>
                        </summary>
                        <p class="mt-1 text-gray-700 dark:text-gray-200">{{ $task['why'] }}</p>
                        <p class="mt-1 text-gray-600 dark:text-gray-300">{{ $task['greplio_status'] }}</p>
                        @if ($task['action_label'] !== null && $task['destination'] !== null)
                            <x-filament::link :href="$task['destination']" target="_blank" class="mt-1">
                                {{ $task['action_label'] }}
                            </x-filament::link>
                        @endif
                    </details>
                @endforeach
            </div>
        </div>
    @endif

    {{-- What looks good --}}
    @if (($what_looks_good ?? []) !== [])
        <div class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('What looks good') }}</p>
            <ul class="mt-1 list-disc space-y-1 pl-5 text-gray-700 dark:text-gray-200">
                @foreach ($what_looks_good as $strength)
                    <li>{{ $strength }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Verification --}}
    @if ($seoHealth !== null)
        <div class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Local SEO health') }}</p>

            <ul class="mt-2 space-y-2">
                @foreach ($seoHealth['dimensions'] as $key => $dimension)
                    <li class="flex flex-wrap items-baseline justify-between gap-2">
                        <span class="text-gray-950 dark:text-white">
                            {{ match ($key) {
                                'profile_basics' => __('Profile basics'),
                                'relevance' => __('Search relevance'),
                                'reputation' => __('Reviews'),
                                'visual_presence' => __('Visual presence'),
                                'services_attributes' => __('Services and attributes'),
                                default => __('Local visibility'),
                            } }}
                        </span>
                        <span class="text-xs {{ $dimension['state'] === 'needs_attention' ? 'text-rose-600 dark:text-rose-400' : ($dimension['state'] === 'opportunity' ? 'text-amber-600 dark:text-amber-400' : 'text-gray-500 dark:text-gray-400') }}">
                            {{ app(\App\Services\LocalSeo\LocalSeoHealthService::class)->label($dimension['state']) }}
                        </span>
                    </li>
                    <li class="-mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $dimension['summary'] }}</li>
                @endforeach
            </ul>

            @if (($seoHealth['top_opportunity'] ?? null) !== null)
                <div class="mt-3 rounded-lg bg-gray-50 px-3 py-2 dark:bg-white/5">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Biggest opportunity') }}</p>
                    <p class="mt-1 text-gray-950 dark:text-white">{{ $seoHealth['top_opportunity']['title'] }}</p>
                    <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ $seoHealth['top_opportunity']['reason'] }}</p>
                    <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">{{ $seoHealth['top_opportunity']['canonical_owner'] }}</p>
                </div>
            @endif
        </div>
    @endif

    <div class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
        <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Verification') }}</p>
        <p class="mt-1 text-gray-700 dark:text-gray-200">
            {{ $primary['verification'] ?? __('Greplio will re-read your profile and confirm any change on the next check.') }}
        </p>
    </div>

    {{-- History (collapsed) --}}
    @if ($history->isNotEmpty())
        <details class="rounded-xl border border-gray-200 px-4 py-3 dark:border-white/10">
            <summary class="cursor-pointer text-gray-950 dark:text-white">{{ __('History') }} ({{ $history->count() }})</summary>
            <ul class="mt-2 divide-y divide-gray-100 dark:divide-white/10">
                @foreach ($history as $issue)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div class="min-w-0">
                            <p class="truncate text-gray-700 dark:text-gray-200">{{ $issue->title }}</p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">{{ $issue->statusDetail() ?? $issue->statusLabel() }}</p>
                        </div>
                        <x-filament::button size="xs" color="gray" wire:click="mountAction('reopenIssue', { issue: {{ $issue->id }} })">
                            {{ __('Bring back') }}
                        </x-filament::button>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>
