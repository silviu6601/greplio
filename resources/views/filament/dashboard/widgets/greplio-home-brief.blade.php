<div class="space-y-4" style="grid-column: 1 / -1;">
    @php($brief = $this->brief())
    @php($header = $brief['header'] ?? [])

    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ trans_choice('Managing :count location|Managing :count locations', (int) ($header['locations'] ?? 0), ['count' => (int) ($header['locations'] ?? 0)]) }}
                · {{ trans_choice(':count action needs you|:count actions need you', (int) ($header['needs_you'] ?? 0), ['count' => (int) ($header['needs_you'] ?? 0)]) }}
                · {{ trans_choice(':count item is ready for review|:count items are ready for review', (int) ($header['ready_for_you'] ?? 0), ['count' => (int) ($header['ready_for_you'] ?? 0)]) }}
            </p>
        </div>

        <label class="text-xs text-gray-500 dark:text-gray-400">
            <span class="mr-2">{{ __('Locations') }}</span>
            <select class="fi-select-input text-sm" wire:change="selectLocation($event.target.value)">
                <option value="">{{ __('All locations') }}</option>
                @foreach ($this->locationOptions() as $id => $name)
                    <option value="{{ $id }}" @selected($locationId === (int) $id)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
    <x-filament::section :heading="__('Needs your attention')">
        @if (($brief['needs_you'] ?? []) === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nothing needs you right now.') }}</p>
        @else
            <ul class="divide-y divide-gray-100 dark:divide-white/10">
                @foreach (array_slice($brief['needs_you_preview'] ?? $brief['needs_you'], 0, 3) as $item)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-1.5">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-gray-950 dark:text-white">
                                {{ $item['location_name'] }} — {{ $item['title'] }}
                            </p>
                            <p class="mt-0.5 line-clamp-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ $item['reason'] }}
                                <span class="text-gray-400 dark:text-gray-500">· {{ $item['canonical_owner'] }}@if ($item['assignee']) · {{ __('assigned to :name', ['name' => $item['assignee']]) }}@endif</span>
                            </p>
                        </div>
                        @if ($item['cta_url'])
                            <x-filament::button tag="a" :href="$item['cta_url']" size="sm">{{ $item['cta_label'] }}</x-filament::button>
                        @endif
                    </li>
                @endforeach
            </ul>

            @if (count($brief['needs_you']) > 3)
                <p class="mt-3 text-xs">
                    <a class="text-primary-600 hover:underline dark:text-primary-400" href="{{ \App\Filament\Dashboard\Pages\StaffTasks::getUrl([], true, 'dashboard', tenant: filament()->getTenant()) }}">
                        {{ __('View all actions (:count)', ['count' => count($brief['needs_you'])]) }}
                    </a>
                </p>
            @endif
        @endif
    </x-filament::section>

    <x-filament::section :heading="__('Ready for you')">
        @if (($brief['ready_for_you'] ?? []) === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Greplio has nothing waiting for your review.') }}</p>
        @else
            <ul class="divide-y divide-gray-100 dark:divide-white/10">
                @foreach (array_slice($brief['ready_for_you_preview'] ?? $brief['ready_for_you'], 0, 3) as $item)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-1.5">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-gray-950 dark:text-white">
                                {{ $item['location_name'] }} — {{ $item['title'] }}
                            </p>
                            <p class="mt-0.5 line-clamp-1 text-xs text-gray-500 dark:text-gray-400">
                                {{ $item['reason'] }} <span class="text-gray-400 dark:text-gray-500">· {{ $item['canonical_owner'] }}</span>
                            </p>
                        </div>
                        @if ($item['cta_url'])
                            <x-filament::button tag="a" :href="$item['cta_url']" size="sm" color="gray">{{ $item['cta_label'] }}</x-filament::button>
                        @endif
                    </li>
                @endforeach
            </ul>

            @if (count($brief['ready_for_you']) > 3)
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('View all prepared work (:count)', ['count' => count($brief['ready_for_you'])]) }}
                </p>
            @endif
        @endif
    </x-filament::section>
    </div>
</div>
