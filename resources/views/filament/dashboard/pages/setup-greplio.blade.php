<x-filament-panels::page>
    @php
        $setup = $this->setupData();
    @endphp

    @if ($setup !== null)
        <div class="space-y-6">
            <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div class="max-w-3xl">
                        <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Welcome / Start Here') }}</p>
                        <h2 class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ __('Set up Greplio') }}</h2>
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                            {{ __('Greplio helps you monitor reviews, spot reputation risks, create safe reply drafts, request honest feedback, and turn follow-up into team tasks.') }}
                        </p>
                        @if ($setup['owner_setup'])
                            <p class="mt-2 text-sm font-medium text-gray-950 dark:text-white">
                                {{ __('Start by adding your first location. Greplio needs at least one location before it can monitor reviews, build scorecards, and create tasks.') }}
                            </p>
                        @endif
                    </div>
                    <div class="w-full lg:max-w-xs">
                        <div class="flex items-center justify-between text-sm text-gray-600 dark:text-gray-300">
                            <span>{{ __('Setup progress') }}</span>
                            <span>{{ __(':completed of :total complete', ['completed' => $setup['completed'], 'total' => $setup['total']]) }}</span>
                        </div>
                        <div class="mt-2 h-2 rounded-full bg-gray-100 dark:bg-gray-800">
                            <div class="h-2 rounded-full bg-teal-600" style="width: {{ $setup['percent'] }}%"></div>
                        </div>
                    </div>
                </div>

                @if ($setup['next'] !== null && $setup['next']['action_url'] !== null)
                    <a href="{{ $setup['next']['action_url'] }}" class="mt-5 inline-flex items-center rounded-md bg-gray-950 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                        {{ $setup['next']['action_label'] }}
                    </a>
                @endif
            </section>

            <section class="grid gap-4 lg:grid-cols-2">
                @foreach ($setup['items'] as $item)
                    <article class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $item['title'] }}</h3>
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $item['description'] }}</p>
                            </div>
                            <span class="shrink-0 rounded-full px-2 py-1 text-xs font-medium ring-1 {{ $item['completed'] ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20' : 'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700' }}">
                                {{ $item['status'] }}
                            </span>
                        </div>

                        @if (($item['meta']['plan_limit'] ?? null) !== null)
                            <p class="mt-3 rounded-md bg-sky-50 px-3 py-2 text-sm text-sky-900 ring-1 ring-sky-700/10 dark:bg-sky-500/10 dark:text-sky-100 dark:ring-sky-400/20">
                                {{ $item['meta']['plan_limit'] }}
                            </p>
                        @endif

                        <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ $item['expectation'] }}</p>

                        <div class="mt-4 flex flex-wrap items-center gap-3">
                            @if ($item['action_url'] !== null && ! $item['completed'])
                                <a href="{{ $item['action_url'] }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                                    {{ $item['action_label'] }}
                                </a>
                            @endif
                            @if ($item['skippable'] && ! $item['completed'])
                                <span class="text-sm text-gray-500 dark:text-gray-400">{{ __('Safe to skip for now') }}</span>
                            @endif
                        </div>
                    </article>
                @endforeach
            </section>
        </div>
    @endif
</x-filament-panels::page>
