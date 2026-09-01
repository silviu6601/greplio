<x-filament-panels::page>
    <div>
        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Group name') }}</label>
                    <input type="text" wire:model="groupName" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" />
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Type') }}</label>
                    <select wire:model="groupType" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                        @foreach (\App\Constants\LocationGroupType::ALL as $type)
                            <option value="{{ $type }}">{{ str_replace('_', ' ', $type) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Regional manager (optional)') }}</label>
                    <select wire:model="groupRegionalManagerUserId" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                        <option value="">—</option>
                        @foreach ($this->groups()['members'] as $member)
                            <option value="{{ $member['id'] }}">{{ $member['name'] }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="mt-3">
                <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Locations in group') }}</label>
                <div class="mt-1 flex max-h-32 flex-wrap gap-2 overflow-y-auto text-xs">
                    @foreach ($this->groups()['locations'] as $location)
                        <label class="flex items-center gap-1 text-gray-600 dark:text-gray-300">
                            <input type="checkbox" wire:model="groupLocationIds" value="{{ $location['id'] }}" class="rounded" />
                            {{ $location['name'] }}
                        </label>
                    @endforeach
                </div>
            </div>
            <div class="mt-3">
                {{ $this->createGroupAction }}
            </div>
        </div>
    </div>

    @php($data = $this->groups())
    <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Groups') }}</h2>
        </div>
        <div class="divide-y divide-gray-950/5 dark:divide-white/5">
            @forelse ($data['groups'] as $group)
                <div class="px-4 py-3 text-sm">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="font-medium text-gray-900 dark:text-white">{{ $group['name'] }}</span>
                        <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', $group['type']) }}</span>
                        <span class="text-xs text-gray-400">{{ count($group['location_ids']) }} {{ __('locations') }}</span>
                    </div>
                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                        {{ implode(', ', array_slice($group['location_names'], 0, 8)) }}{{ count($group['location_names']) > 8 ? '…' : '' }}
                    </p>
                    <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                        <span class="text-gray-400">{{ __('Regional managers') }}:
                            @foreach ($data['members'] as $member)
                                @if (in_array($member['id'], $group['assigned_user_ids'], true)){{ $member['name'] }}@endif
                            @endforeach
                        </span>
                    </div>
                </div>
            @empty
                <div class="px-4 py-3 text-sm text-gray-400">{{ __('No location groups yet.') }}</div>
            @endforelse
        </div>
    </div>
</x-filament-panels::page>
