<x-filament-panels::page>
    <div class="flex flex-wrap gap-2">
        @foreach ($this->sections() as $key => $section)
            <button
                type="button"
                wire:click="setState('{{ $key }}')"
                class="rounded-full px-3 py-1.5 text-sm {{ $state === $key ? 'bg-primary-600 text-white' : 'bg-gray-100 text-gray-700 dark:bg-white/10 dark:text-gray-200' }}"
            >
                {{ $section['label'] }} ({{ $section['count'] }})
            </button>
        @endforeach
    </div>

    {{ $this->table }}
</x-filament-panels::page>
