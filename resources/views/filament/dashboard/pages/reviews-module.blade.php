<x-filament-panels::page>
    @php
        $cards = $this->reviewCards();
    @endphp

    <div class="space-y-6" data-greplio-reviews-hub>
        <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Reviews') }}</h2>
            <p class="mt-1 max-w-3xl text-sm text-gray-600 dark:text-gray-300">{{ __('Manage reviews, risks, reportable content, and AI reply drafts.') }}</p>
        </section>

        <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" aria-label="{{ __('Reviews workflow') }}">
            @foreach ($cards as $card)
                @if ($card['enabled'] && $card['url'])
                    <a href="{{ $card['url'] }}" class="block rounded-lg border border-gray-200 bg-white p-4 text-sm shadow-sm transition hover:border-teal-300 hover:bg-teal-50/50 dark:border-gray-800 dark:bg-gray-900 dark:hover:border-teal-700 dark:hover:bg-teal-950/30" data-greplio-reviews-card="{{ \Illuminate\Support\Str::slug($card['label']) }}">
                        <span class="font-medium text-gray-950 dark:text-white">{{ $card['label'] }}</span>
                        <span class="mt-1 block text-gray-600 dark:text-gray-300">{{ $card['description'] }}</span>
                    </a>
                @else
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm dark:border-gray-800 dark:bg-gray-950/40" data-greplio-reviews-card="{{ \Illuminate\Support\Str::slug($card['label']) }}">
                        <div class="font-medium text-gray-950 dark:text-white">{{ $card['label'] }}</div>
                        <p class="mt-1 text-gray-600 dark:text-gray-300">{{ $card['description'] }}</p>
                        <span class="mt-3 inline-flex rounded-md bg-gray-100 px-2 py-1 text-xs font-medium text-gray-600 ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">{{ __('Requires permission') }}</span>
                    </div>
                @endif
            @endforeach
        </section>
    </div>
</x-filament-panels::page>
