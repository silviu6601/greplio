<x-filament-panels::page>
    <div>
        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Tenant UUID') }}</label>
                    <input type="text" wire:model="tenantUuid" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" placeholder="00000000-0000-0000-0000-000000000000" />
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Display name override (optional)') }}</label>
                    <input type="text" wire:model="displayNameOverride" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" />
                </div>
            </div>
            <p class="mt-2 text-xs text-gray-400">{{ __('Linking an existing tenant requires tenant-owner authorization. No tenant data or billing is moved.') }}</p>
            <div class="mt-3">
                {{ $this->linkClientAction }}
            </div>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Managed clients') }}</h2>
        </div>
        <div class="divide-y divide-gray-950/5 dark:divide-white/5">
            @forelse ($this->relationships()['relationships'] as $row)
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 text-sm">
                    <span class="font-medium text-gray-900 dark:text-white">{{ $row['name'] }}</span>
                    <span class="text-xs text-gray-400">{{ $row['tenant_uuid'] }}</span>
                    <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', $row['status']) }}</span>
                    <span class="text-xs text-gray-400">{{ __('Managed since') }} {{ $row['managed_since'] ?? '—' }}</span>
                    <span class="ml-auto">
                        {{ $this->revokeClientAction->arguments(['tenant_id' => $row['tenant_id']]) }}
                    </span>
                </div>
            @empty
                <div class="px-4 py-3 text-sm text-gray-400">{{ __('No managed clients yet.') }}</div>
            @endforelse
        </div>
    </div>
</x-filament-panels::page>
