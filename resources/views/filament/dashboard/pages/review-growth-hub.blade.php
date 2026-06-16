<x-filament-panels::page>
    <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
        @foreach ($this->links() as $link)
            <a
                href="{{ $link['url'] }}"
                class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm transition hover:border-primary-500 hover:shadow-md dark:border-gray-700 dark:bg-gray-900"
            >
                <div class="text-base font-semibold text-gray-950 dark:text-white">{{ $link['label'] }}</div>
                <div class="mt-2 text-sm leading-6 text-gray-600 dark:text-gray-400">{{ $link['description'] }}</div>
            </a>
        @endforeach
    </div>
</x-filament-panels::page>
