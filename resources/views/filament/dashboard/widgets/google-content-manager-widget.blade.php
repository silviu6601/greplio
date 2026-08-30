@php
    $briefing = $this->briefing();
@endphp

<x-filament-widgets::widget>
    <x-filament::section data-google-content-manager>
        <div class="mb-4">
            <h2 class="text-lg font-semibold text-gray-950 dark:text-white">
                {{ __('Greplio Content Manager') }}
            </h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('AI Google Reputation & Growth Manager') }}
            </p>
            <p class="mt-1 text-sm font-medium text-teal-700 dark:text-teal-400">
                {{ __('Knows when your locations need fresh Google content.') }}
            </p>
        </div>

        @if (($briefing['empty'] ?? false) === true)
            <div class="rounded-lg bg-gray-50 px-4 py-6 dark:bg-gray-950">
                <p class="text-sm font-medium text-gray-900 dark:text-white">
                    {{ __('No locations are assigned yet. Add a location to start watching posting cadence.') }}
                </p>
            </div>
        @else
            <div class="space-y-5">
                <div>
                    <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                        {{ __('What I found') }}
                    </h3>
                    <ul class="mt-2 space-y-1">
                        @foreach ($briefing['found'] as $item)
                            <li class="flex items-start gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full {{ $item['tone'] === 'danger' ? 'bg-red-500' : ($item['tone'] === 'positive' ? 'bg-teal-500' : 'bg-amber-500') }}"></span>
                                {{ $item['text'] }}
                            </li>
                        @endforeach
                    </ul>
                </div>

                @if (count($briefing['prepared_posts'] ?? []) > 0)
                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            {{ __('What Greplio prepared') }}
                        </h3>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($briefing['prepared_posts'] as $post)
                                <div class="rounded-lg bg-teal-50 px-3 py-2.5 ring-1 ring-teal-100 dark:bg-teal-500/10 dark:ring-teal-500/20" data-content-manager-prepared-post>
                                    <span class="block text-sm font-medium text-gray-900 dark:text-white">"{{ $post['title'] }}"</span>
                                    <span class="mt-0.5 block text-sm text-gray-700 dark:text-gray-300">{{ $post['location_name'] }}</span>
                                    <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">
                                        {{ $post['has_image'] ? __('Prepared by Greplio — review before publishing.') : __('Copy prepared by Greplio — review before adding an image or publishing.') }}
                                        @if (filled($post['language']))
                                            · {{ strtoupper((string) $post['language']) }}
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (count($briefing['best_next_content'] ?? []) > 0)
                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            {{ __('Best next content') }}
                        </h3>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($briefing['best_next_content'] as $item)
                                @php $url = $this->createFromSuggestionUrl($item); @endphp
                                <div class="rounded-lg bg-gray-50 px-3 py-2.5 ring-1 ring-gray-200 dark:bg-gray-950 dark:ring-gray-800">
                                    <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ $item['location_name'] }}</span>
                                    <span class="mt-0.5 block text-sm text-gray-700 dark:text-gray-300">"{{ $item['candidate_title'] }}"</span>
                                    <span class="mt-1 block text-xs text-gray-500 dark:text-gray-400">{{ $item['reason'] }} · {{ $item['why_selected'] }}</span>
                                    @if ($url !== null)
                                        <a href="{{ $url }}" class="mt-2 inline-flex items-center gap-1.5 text-sm font-medium text-teal-700 hover:text-teal-600 dark:text-teal-400" data-content-manager-create-post>
                                            {{ __('Create the post') }}
                                            <span aria-hidden="true">&rarr;</span>
                                        </a>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (count($briefing['needs_you'] ?? []) > 0)
                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            {{ __('Needs you') }}
                        </h3>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($briefing['needs_you'] as $item)
                                <a
                                    href="{{ $this->needsYouUrl($item) }}"
                                    class="group flex items-start justify-between gap-3 rounded-lg bg-gray-50 px-3 py-2.5 ring-1 ring-gray-200 hover:bg-gray-100 dark:bg-gray-950 dark:ring-gray-800 dark:hover:bg-gray-900"
                                    data-content-manager-needs-you="{{ $item['key'] }}"
                                >
                                    <span>
                                        <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ $item['title'] }}</span>
                                        @if (filled($item['detail'] ?? ''))
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $item['detail'] }}</span>
                                        @endif
                                    </span>
                                    <span class="inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-xs font-bold {{ $item['tone'] === 'danger' ? 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-400' : 'bg-teal-50 text-teal-700 dark:bg-teal-500/10 dark:text-teal-400' }}">
                                        {{ $item['count'] }}
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (count($briefing['next'] ?? []) > 0)
                    <div class="rounded-lg bg-teal-50 px-4 py-3 ring-1 ring-teal-100 dark:bg-teal-500/10 dark:ring-teal-500/20" data-content-manager-next>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-teal-700 dark:text-teal-400">
                            {{ __('What happens next') }}
                        </h3>
                        @foreach ($briefing['next'] as $sentence)
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $sentence }}</p>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
