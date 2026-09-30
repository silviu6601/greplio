<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ __('bundle.social status') }}</x-slot>
        <x-slot name="description">
            {{ __('Connect flow, OAuth and platform tokens are owned by bundle.social. Greplio stores only account metadata and publish toggles.') }}
        </x-slot>

        <div class="flex flex-wrap items-center gap-3">
            <x-filament::badge :color="$this->bundleConfigured() ? 'success' : 'danger'">
                {{ $this->bundleConfigured() ? __('bundle.social configured') : __('bundle.social not configured') }}
            </x-filament::badge>

            @foreach ($this->connectablePlatforms() as $platform)
                <x-filament::button size="sm" wire:click="connect('{{ $platform->value }}')" icon="heroicon-o-link">
                    {{ __('Connect') }} {{ $platform->label() }}
                </x-filament::button>
            @endforeach
        </div>

        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            {{ __('Only networks with a connected account in the marketing team can be a publish target.') }}
        </p>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Connected accounts') }}</x-slot>
        <div class="mb-4">
            <x-filament::button size="sm" color="gray" wire:click="refresh" icon="heroicon-o-arrow-path">
                {{ __('Refresh accounts') }}
            </x-filament::button>
        </div>

        <div class="divide-y divide-gray-200 dark:divide-white/10">
            @forelse ($this->accounts() as $account)
                <div class="flex flex-wrap items-center justify-between gap-3 py-3">
                    <div>
                        <div class="flex items-center gap-2">
                            <x-filament::badge :color="$account->isConnected() ? 'success' : 'danger'">
                                {{ $account->platformLabel() }}
                            </x-filament::badge>
                            <span class="font-medium">{{ $account->name ?: $account->handle ?: $account->remote_id }}</span>
                        </div>
                        <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('Remote id') }}: {{ $account->remote_id ?: '—' }} ·
                            {{ __('Last sync') }}: {{ $account->last_synced_at?->diffForHumans() ?: '—' }}
                            @if ($account->last_error)
                                · {{ $account->last_error }}
                            @endif
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <x-filament::badge :color="$account->publishing_enabled ? 'success' : 'gray'">
                            {{ $account->publishing_enabled ? __('Publishing enabled') : __('Publishing off') }}
                        </x-filament::badge>
                        <x-filament::button size="xs" color="gray" wire:click="togglePublishing({{ $account->getKey() }})">
                            {{ $account->publishing_enabled ? __('Disable publishing') : __('Enable publishing') }}
                        </x-filament::button>
                        <x-filament::button size="xs" color="danger" wire:click="disconnect({{ $account->getKey() }})" wire:confirm="{{ __('Mark this account disconnected?') }}">
                            {{ __('Disconnect') }}
                        </x-filament::button>
                    </div>
                </div>
            @empty
                <p class="py-3 text-sm text-gray-500 dark:text-gray-400">{{ __('No accounts connected yet.') }}</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
