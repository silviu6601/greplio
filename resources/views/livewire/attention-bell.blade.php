<div x-data x-init="
    if (! window.greplioAttention) {
        window.greplioAttention = true;
        let timer;
        Livewire.hook('commit', ({ component, commit, succeed }) => succeed(() => {
            // Only something the owner did can change the list; lazy loading and incoming events cannot.
            if (component.name === 'attention-bell' || ! commit.calls.some((call) => ! call.method.startsWith('__'))) return;
            clearTimeout(timer);
            timer = setTimeout(() => Livewire.dispatch('attention-changed'), 500);
        }));
    }
">
    <x-filament::dropdown placement="bottom-end" width="xs" shift teleport>
        <x-slot name="trigger">
            <x-filament::icon-button color="gray" icon="heroicon-o-bell" :badge="$total ?: null"
                :label="$total ? __('Notifications: :count waiting on you', ['count' => $total]) : __('Notifications')" />
        </x-slot>

        <x-filament::dropdown.header>{{ __('Waiting on you') }}: {{ $name }}</x-filament::dropdown.header>
        <x-filament::dropdown.list>
            @forelse ($items as $item)
                <x-filament::dropdown.list.item tag="a" :href="$item['url']">{{ $item['text'] }}</x-filament::dropdown.list.item>
            @empty
                <p class="p-2 text-sm text-gray-600 dark:text-gray-400">{{ __('Nothing needs your decision right now.') }}</p>
            @endforelse
        </x-filament::dropdown.list>
    </x-filament::dropdown>
</div>
