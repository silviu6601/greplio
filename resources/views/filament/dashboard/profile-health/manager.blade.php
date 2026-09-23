{{--
    Step 35B — the KISS Google Profile Manager.

    One row per location, one primary task each. Data comes from
    ProfileHealthCustomerContract (deterministic, no provider/AI call on render).
--}}
@php
    $board = $this->board();
    $summary = $board['summary'];
@endphp

<x-filament-panels::page>
    @if (! $this->canonicalEnabled())
        {{-- Rollback path: the legacy flat profile checklist. --}}
        @include('filament.dashboard.profile-health.legacy-checklist', [
            'issues' => $this->issues(),
            'createPostUrl' => $this->createGooglePostUrl(),
        ])
    @else
    <div class="space-y-5">
        {{-- Compact top summary: only what helps decide. --}}
        {{-- Step 36B.1 — one compact line, real separators, zero-value fragments hidden. --}}
        @php
            $summaryParts = array_values(array_filter([
                trans_choice('{1} :count location checked|[2,*] :count locations checked', $summary['locations'], ['count' => $summary['locations']]),
                (int) $summary['need_attention'] > 0 ? __(':count need you', ['count' => $summary['need_attention']]) : null,
                (int) $summary['ready_for_review'] > 0 ? __(':count ready for review', ['count' => $summary['ready_for_review']]) : null,
                (int) ($summary['monitoring'] ?? 0) > 0 ? __(':count monitoring', ['count' => (int) $summary['monitoring']]) : null,
                (int) $summary['waiting_verification'] > 0 ? __(':count waiting for verification', ['count' => $summary['waiting_verification']]) : null,
            ]));
        @endphp
        <div class="rounded-xl border border-gray-200 bg-white px-4 py-3 text-sm text-gray-700 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200">
            {{ implode(' · ', $summaryParts) }}
        </div>

        @if ($summary['locations'] === 0)
            <x-filament::section compact>
                <p class="text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Add a location and Greplio will keep its Google profile checked.') }}
                </p>
            </x-filament::section>
        @endif

        {{--
            Step 36B.1 — only shown while a recommendation refresh is genuinely
            active (enqueued within the last 30 minutes). Internal "plan" wording
            is never exposed.
        --}}
        @if ($this->refreshingPlanCount() > 0)
            <div class="flex items-start gap-2 rounded-xl border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-300">
                <x-heroicon-o-arrow-path class="mt-0.5 h-4 w-4 shrink-0 text-gray-400" />
                <p>{{ trans_choice('Updating profile recommendations for :count location…|Updating profile recommendations for :count locations…', $this->refreshingPlanCount(), ['count' => $this->refreshingPlanCount()]) }}</p>
            </div>
        @endif

        <div class="overflow-hidden rounded-xl border border-gray-200 dark:border-white/10">
            <table class="w-full text-left text-sm">
                <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:bg-white/5 dark:text-gray-400">
                    <tr>
                        <th class="px-4 py-2 font-medium">{{ __('Location') }}</th>
                        <th class="px-4 py-2 font-medium">{{ __('Workflow state') }}</th>
                        <th class="px-4 py-2 font-medium">{{ __('Local SEO health') }}</th>
                        <th class="px-4 py-2 font-medium">{{ __('Most important thing') }}</th>
                        <th class="px-4 py-2 font-medium text-right">{{ __('Action') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white dark:divide-white/10 dark:bg-gray-900">
                    @foreach ($board['locations'] as $row)
                        <tr class="align-top">
                            <td class="px-4 py-3 align-top">
                                <p class="font-medium text-gray-950 dark:text-white">{{ $row['location'] }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $row['city'] }}</p>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Last checked') }}: {{ $row['last_checked'] }}</p>
                            </td>
                            <td class="px-4 py-3 align-top">
                                <span class="text-xs text-gray-500 dark:text-gray-400 lg:hidden">{{ __('Workflow state') }}: </span>
                                <x-filament::badge :color="$row['state'] === 'needs_you' ? 'warning' : ($row['state'] === 'ready_for_you' ? 'info' : 'gray')">
                                    {{ $row['status_label'] }}
                                </x-filament::badge>
                            </td>
                            @php($seo = app(\App\Services\LocalSeo\LocalSeoHealthService::class)->forLocation(\App\Models\Location::query()->find($row['location_id'])))
                            <td class="px-4 py-3 align-top">
                                <span class="text-xs text-gray-500 dark:text-gray-400 lg:hidden">{{ __('Local SEO health') }}: </span>
                                <x-filament::badge :color="match ($seo['overall_state']) {
                                    'needs_attention' => 'danger',
                                    'opportunity' => 'warning',
                                    'strong' => 'success',
                                    default => 'gray',
                                }">
                                    {{ $seo['overall_label'] }}
                                </x-filament::badge>
                            </td>
                            <td class="px-4 py-3 align-top">
                                <p class="text-gray-950 dark:text-white">{{ $row['most_important'] }}</p>
                                <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ $row['greplio_status'] }}</p>
                                @if (($row['post_handoff'] ?? null) !== null)
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $row['post_handoff']['message'] }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3 align-top">
                                <div class="flex flex-wrap items-center justify-end gap-2">
                                    @if ($row['action_label'] !== null && $row['action_url'] !== null)
                                        <x-filament::button tag="a" :href="$row['action_url']" target="_blank" size="sm" :color="$row['state'] === 'ready_for_you' ? 'info' : 'primary'">
                                            {{ $row['action_label'] }}
                                        </x-filament::button>
                                    @endif
                                    <x-filament::button size="sm" color="gray" wire:click="mountAction('locationDetails', { location: {{ $row['location_id'] }} })">
                                        {{ __('Details') }}
                                    </x-filament::button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif

    <x-filament-actions::modals />
</x-filament-panels::page>
