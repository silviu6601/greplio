@php
    $sections = $this->moduleSections();
@endphp

<div class="space-y-6" data-greplio-module-hub>
    <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
        <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ $this->getTitle() }}</h2>
        <p class="mt-1 max-w-3xl text-sm text-gray-600 dark:text-gray-300">{{ $this->moduleDescription() }}</p>
    </section>

    @foreach ($sections as $section)
        <section class="space-y-3" data-greplio-module-section="{{ \Illuminate\Support\Str::slug($section['title']) }}">
            <div>
                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ $section['title'] }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $section['description'] }}</p>
            </div>

            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($section['links'] as $link)
                    @if ($link['disabled'] ?? false)
                        <div class="rounded-lg border border-gray-200 bg-gray-50 p-4 text-sm dark:border-gray-800 dark:bg-gray-950/40" data-greplio-module-card="{{ \Illuminate\Support\Str::slug($link['label']) }}">
                            <div class="font-medium text-gray-950 dark:text-white">{{ $link['label'] }}</div>
                            <p class="mt-1 text-gray-600 dark:text-gray-300">{{ $link['description'] }}</p>
                            <span class="mt-3 inline-flex rounded-md bg-gray-100 px-2 py-1 text-xs font-medium text-gray-600 ring-1 ring-gray-200 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">{{ __('Phase 2') }}</span>
                        </div>
                    @else
                        <a href="{{ $link['url'] }}" class="block rounded-lg border border-gray-200 bg-white p-4 text-sm shadow-sm transition hover:border-teal-300 hover:bg-teal-50/50 dark:border-gray-800 dark:bg-gray-900 dark:hover:border-teal-700 dark:hover:bg-teal-950/30" data-greplio-module-card="{{ \Illuminate\Support\Str::slug($link['label']) }}">
                            <span class="font-medium text-gray-950 dark:text-white">{{ $link['label'] }}</span>
                            <span class="mt-1 block text-gray-600 dark:text-gray-300">{{ $link['description'] }}</span>
                        </a>
                    @endif
                @endforeach
            </div>
        </section>
    @endforeach
</div>
