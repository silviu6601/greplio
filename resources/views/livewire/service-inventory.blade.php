<div class="greplio-card p-4">
    <h3 class="greplio-item-title">{{ __('What you offer') }}</h3>
    <p class="greplio-supporting">{{ __('Confirm each service you really offer. I never add one without your yes.') }}</p>

    <ul class="mt-2 divide-y divide-gray-200 dark:divide-white/10">
        @forelse ($items as $item)
            <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-3">
                <div class="min-w-0">
                    <p class="font-semibold text-gray-950 dark:text-white">{{ $item['name'] }}</p>
                    <p class="greplio-supporting">{{ $item['source_label'] }}</p>
                </div>
                @if ($canManage)
                    <div class="flex flex-wrap gap-2">
                        @if (in_array($item['state'], ['candidate', 'declined'], true))
                            <x-filament::button size="sm" color="success" wire:click="confirm('{{ $item['name'] }}')">{{ __('Confirm') }}</x-filament::button>
                        @endif
                        @if (in_array($item['state'], ['candidate', 'confirmed'], true))
                            <x-filament::button size="sm" color="gray" wire:click="decline('{{ $item['name'] }}')">{{ __('Decline') }}</x-filament::button>
                        @endif
                        @if (in_array($item['state'], ['candidate', 'confirmed'], true))
                            <x-filament::button size="sm" color="gray" wire:click="unsure('{{ $item['name'] }}')">{{ __('Not sure') }}</x-filament::button>
                        @endif
                    </div>
                @endif
            </li>
        @empty
            <li class="py-3 greplio-body">{{ __('No services found yet. Add the first one below.') }}</li>
        @endforelse
    </ul>

    @if ($canManage)
        <div class="mt-3 flex flex-col gap-2 sm:flex-row sm:items-end">
            <x-filament::input.wrapper class="w-full">
                <x-filament::input type="text" wire:model="newService" :placeholder="__('Add another service you offer')" />
            </x-filament::input.wrapper>
            <x-filament::button wire:click="add" class="min-h-11">{{ __('Add service') }}</x-filament::button>
        </div>
    @endif
</div>
