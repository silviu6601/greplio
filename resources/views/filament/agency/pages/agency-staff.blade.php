<x-filament-panels::page>
    <div>
        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Staff email') }}</label>
                    <input type="email" wire:model="staffEmail" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" />
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Role') }}</label>
                    <select wire:model="staffRole" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                        <option value="agency_owner">{{ __('Owner') }}</option>
                        <option value="agency_manager">{{ __('Manager') }}</option>
                        <option value="agency_analyst">{{ __('Analyst (viewer)') }}</option>
                    </select>
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Client scope') }}</label>
                    <div class="mt-1 flex items-center gap-2 text-sm">
                        <input type="checkbox" wire:model="staffAllClients" id="staffAllClients" class="rounded" />
                        <label for="staffAllClients" class="text-gray-600 dark:text-gray-300">{{ __('All managed clients') }}</label>
                    </div>
                </div>
            </div>
            <div class="mt-3">
                {{ $this->assignStaffAction }}
            </div>
        </div>
    </div>

    @php($data = $this->staff())
    <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Staff assignments') }}</h2>
        </div>
        <div class="divide-y divide-gray-950/5 dark:divide-white/5">
            @forelse ($data['staff'] as $row)
                <div class="px-4 py-3 text-sm">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="font-medium text-gray-900 dark:text-white">{{ $row['name'] }}</span>
                        <span class="text-xs text-gray-400">{{ $row['email'] }}</span>
                        <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', $row['role']) }}</span>
                        <span class="text-xs text-gray-400">{{ $row['all_clients'] ? __('All clients') : __('Restricted to '.count($row['scope_tenant_ids']).' client(s)') }}</span>
                        <span class="ml-auto">{{ $this->revokeStaffAction->arguments(['user_id' => $row['user_id']]) }}</span>
                    </div>
                    @if (! $row['all_clients'])
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($data['client_options'] as $option)
                                <label class="flex items-center gap-1 text-xs text-gray-500 dark:text-gray-400">
                                    <input
                                        type="checkbox"
                                        wire:model="scopes.{{ $row['user_id'] }}.{{ $option['id'] }}"
                                        value="{{ $option['id'] }}"
                                        @checked(in_array($option['id'], $row['scope_tenant_ids'], true))
                                        class="rounded"
                                    />
                                    {{ $option['name'] }}
                                </label>
                            @endforeach
                        </div>
                    @endif
                </div>
            @empty
                <div class="px-4 py-3 text-sm text-gray-400">{{ __('No staff assigned yet.') }}</div>
            @endforelse
        </div>
    </div>
</x-filament-panels::page>
