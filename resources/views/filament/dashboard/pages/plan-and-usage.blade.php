<x-filament-panels::page>
    @php($data = $this->usage())
    @if (($data['no_tenant'] ?? false))
        <p class="text-sm text-gray-500">{{ __('No workspace selected.') }}</p>
    @else
        <div class="space-y-6">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Current plan') }}</p>
                    <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $data['current_plan']['name'] ?? __('No Greplio plan') }}</p>
                    <p class="text-xs text-gray-400">{{ __('Billing status') }}: {{ $data['readiness']['subscription_status'] ?? 'none' }}</p>
                </div>
                <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Locations used') }}</p>
                    <p class="text-lg font-semibold text-gray-950 dark:text-white">
                        {{ $data['location_capacity']['current_location_count'] }}
                        @if ($data['location_capacity']['max_locations'] !== null)
                            / {{ $data['location_capacity']['max_locations'] }}
                        @else
                            {{ __('(unlimited)') }}
                        @endif
                    </p>
                </div>
                <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Features included') }}</p>
                    <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $data['entitlement']['capabilities'] ? count($data['entitlement']['capabilities']) : 0 }}</p>
                </div>
                <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
                    <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Features requiring upgrade') }}</p>
                    <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ count($data['entitlement']['locked_capabilities']) }}</p>
                </div>
            </div>

            @if ($data['location_capacity']['can_add_location'] === false)
                <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-white/10 dark:bg-amber-500/5 dark:text-amber-200">
                    {{ __('You reached your plan location capacity. Existing locations remain fully intact; add locations after upgrading.') }}
                </div>
            @endif

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                    <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Included capabilities') }}</h2>
                    </div>
                    <ul class="divide-y divide-gray-950/5 px-4 dark:divide-white/5">
                        @forelse ($data['entitlement']['capability_labels'] as $key => $label)
                            <li class="py-2 text-sm text-gray-700 dark:text-gray-300">{{ $label }}</li>
                        @empty
                            <li class="py-2 text-sm text-gray-400">{{ __('No Greplio plan entitlements resolved yet.') }}</li>
                        @endforelse
                    </ul>
                </div>
                <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                    <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Upgrade required') }}</h2>
                        <p class="mt-0.5 text-xs text-gray-400">{{ __('Locked on the current plan. Historical data is preserved; nothing is deleted on downgrade.') }}</p>
                    </div>
                    <ul class="divide-y divide-gray-950/5 px-4 dark:divide-white/5">
                        @forelse ($data['entitlement']['locked_capabilities'] as $capability)
                            <li class="py-2 text-sm text-gray-500 dark:text-gray-400">{{ $data['entitlement']['locked_labels'][$capability] ?? str_replace('_', ' ', $capability) }}</li>
                        @empty
                            <li class="py-2 text-sm text-gray-400">{{ __('Nothing is locked on this plan.') }}</li>
                        @endforelse
                    </ul>
                </div>
            </div>

            @if (($data['upgrade_targets'] ?? []) !== [])
                <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                    <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Upgrade your plan') }}</h2>
                        <p class="mt-0.5 text-xs text-gray-400">{{ __('Checkout continues through the existing Lemon Squeezy billing flow.') }}</p>
                    </div>
                    <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                        @foreach ($data['upgrade_targets'] as $target)
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3">
                                <span class="text-sm font-medium text-gray-900 dark:text-white">{{ $target['plan_name'] }}</span>
                                @if ($target['max_locations'] > 0)
                                    <span class="text-xs text-gray-400">{{ $target['max_locations'] }} {{ __('locations') }}</span>
                                @endif
                                <a href="{{ $target['checkout_url'] }}" class="ml-auto rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-sky-500">{{ __('Choose plan') }}</a>
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($data['can_provision_agency'] ?? false)
                <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                    <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Agency access') }}</h2>
                        <p class="mt-0.5 text-xs text-gray-400">{{ __('Create an agency account with the same login, then invite staff, configure branding, and link or provision client workspaces.') }}</p>
                    </div>
                    <div class="px-4 py-3">
                        <button type="button" wire:click="mountAction('createAgency')" class="rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-sky-500">{{ __('Create agency account') }}</button>
                    </div>
                </div>
            @endif

            <p class="text-xs text-gray-400">
                {{ __('Entitlement source') }}:
                @if (($data['entitlement']['source'] ?? '') === 'subscription')
                    {{ __('Your subscription') }}
                @else
                    {{ __('None yet') }}
                @endif
                · {{ __('Trial') }}:
                @if (($data['readiness']['trial_state'] ?? '') === 'on_trial')
                    {{ __('Trial active') }}
                @else
                    {{ __('Not on trial') }}
                @endif
                · {{ __('Causality') }}: not_claimed
            </p>
        </div>
    @endif
</x-filament-panels::page>
