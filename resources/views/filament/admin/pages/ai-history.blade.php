<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ __('Executions') }}</x-slot>
        <x-filament::input.wrapper class="mb-3">
            <x-filament::input type="search" wire:model.live.debounce.400ms="search" :placeholder="__('Search operation, model or status')" :aria-label="__('Search executions')" />
        </x-filament::input.wrapper>
        @include('filament.admin.pages.partials.ai-executions', ['executions' => $this->executions()])
    </x-filament::section>

    <x-filament::section collapsible>
        <x-slot name="heading">{{ __('Activation history') }}</x-slot>
        <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
            @forelse ($this->events() as $event)
                <li class="py-2 break-words">{{ $event->created_at }} · {{ str_replace('_', ' ', $event->action) }} · {{ $event->notes }} · {{ __('user') }} #{{ $event->actor_id }}</li>
            @empty
                <li class="greplio-supporting">{{ __('No change yet.') }}</li>
            @endforelse
        </ul>
    </x-filament::section>
</x-filament-panels::page>
