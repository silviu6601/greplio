<div>
    {{-- Summary bar --}}
    <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="flex items-center gap-3 rounded-lg border border-green-200 bg-green-50 px-3 py-2 dark:border-green-500/20 dark:bg-green-500/10">
            <span class="text-lg font-semibold tabular-nums text-green-800 dark:text-green-400">{{ $readyCount }}</span>
            <span class="text-xs text-green-600 dark:text-green-500">{{ __('Ready to review') }}</span>
        </div>
        <div class="flex items-center gap-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 dark:border-amber-500/20 dark:bg-amber-500/10">
            <span class="text-lg font-semibold tabular-nums text-amber-800 dark:text-amber-400">{{ $needsCheckCount }}</span>
            <span class="text-xs text-amber-600 dark:text-amber-500">{{ __('Needs source check') }}</span>
        </div>
        <div class="flex items-center gap-3 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 dark:border-gray-500/20 dark:bg-gray-500/10">
            <span class="text-lg font-semibold tabular-nums text-gray-800 dark:text-gray-400">{{ $hiddenCount }}</span>
            <span class="text-xs text-gray-600 dark:text-gray-500">{{ __('Hidden') }}</span>
        </div>
        <div class="flex items-center gap-3 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 dark:border-blue-500/20 dark:bg-blue-500/10">
            <span class="text-lg font-semibold tabular-nums text-blue-800 dark:text-blue-400">{{ $total }}</span>
            <span class="text-xs text-blue-600 dark:text-blue-500">{{ __('Total ideas') }}</span>
        </div>
    </div>

    @if($ideas->isEmpty())
        <div class="flex flex-col items-center justify-center py-16 text-center">
            <x-heroicon-o-light-bulb class="mb-4 h-12 w-12 text-gray-300 dark:text-gray-600" />
            <h3 class="text-lg font-medium text-gray-700 dark:text-gray-300">{{ __('No post ideas yet') }}</h3>
            <p class="mt-1 max-w-sm text-sm text-gray-500 dark:text-gray-400">
                {{ __('Greplio will generate Brand Voice-aware post ideas from local events. Check back soon.') }}
            </p>
        </div>
    @else
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @foreach($ideas as $idea)
                <div
                    x-data="{ open: false, copied: false }"
                    class="flex flex-col rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800"
                >
                    {{-- Header --}}
                    <div class="px-5 pt-5">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <h4 class="text-base font-semibold text-gray-900 dark:text-gray-100">{{ $idea->title }}</h4>
                                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $idea->location?->name }}</p>
                            </div>
                            @if($idea->needs_source_check)
                                <span class="shrink-0 rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700 dark:bg-amber-500/20 dark:text-amber-400">
                                    {{ __('Verify') }}
                                </span>
                            @endif
                        </div>
                    </div>

                    {{-- Draft preview --}}
                    <div class="px-5 pt-3">
                        <p class="text-sm leading-relaxed text-gray-700 dark:text-gray-300">
                            {{ $idea->suggested_post_text }}
                        </p>
                        @if($idea->suggested_cta)
                            <span class="mt-2 inline-block rounded-full bg-blue-100 px-2.5 py-0.5 text-xs font-medium text-blue-700 dark:bg-blue-500/20 dark:text-blue-400">
                                {{ $idea->suggested_cta }}
                            </span>
                        @endif
                    </div>

                    {{-- Why this helps --}}
                    <div class="px-5 pt-3">
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $idea->why_this_helps }}</p>
                    </div>

                    {{-- Expandable sections --}}
                    <div x-show="open" class="space-y-3 border-t border-gray-100 px-5 py-3 dark:border-gray-700">
                        {{-- What to verify --}}
                        <div>
                            <p class="text-xs font-medium text-gray-600 dark:text-gray-400">{{ __('What to verify') }}</p>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-500">{{ $idea->what_to_verify }}</p>
                        </div>

                        {{-- Photo brief --}}
                        @if($idea->suggested_photo_brief)
                        <div>
                            <p class="text-xs font-medium text-gray-600 dark:text-gray-400">{{ __('Photo idea') }}</p>
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-500">{{ $idea->suggested_photo_brief }}</p>
                        </div>
                        @endif

                        {{-- Sources --}}
                        <div>
                            <p class="text-xs font-medium text-gray-600 dark:text-gray-400">{{ __('Sources') }} ({{ $idea->source_count }})</p>
                            <div class="mt-1 flex flex-wrap gap-1">
                                @foreach(array_slice($idea->source_domains ?? [], 0, 5) as $domain)
                                    <span class="rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-500 dark:bg-gray-700 dark:text-gray-400">{{ $domain }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    {{-- Actions row --}}
                    <div class="mt-auto flex flex-wrap items-center gap-2 border-t border-gray-100 px-5 py-3 dark:border-gray-700">
                        <button
                            type="button"
                            @click="open = !open"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-300 dark:hover:bg-gray-600"
                        >
                            <x-heroicon-o-eye class="h-3.5 w-3.5" />
                            {{ __('Details') }}
                        </button>
                        <button
                            type="button"
                            @click="navigator.clipboard.writeText('{{ $idea->suggested_post_text }}'); copied = true; setTimeout(() => copied = false, 2000)"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-blue-100 px-3 py-1.5 text-xs font-medium text-blue-700 hover:bg-blue-200 dark:bg-blue-500/20 dark:text-blue-400 dark:hover:bg-blue-500/30"
                        >
                            <x-heroicon-o-clipboard class="h-3.5 w-3.5" />
                            <span x-show="!copied">{{ __('Copy') }}</span>
                            <span x-show="copied" x-cloak>{{ __('Copied!') }}</span>
                        </button>
                        <button
                            type="button"
                            wire:click="dismissIdea({{ $idea->id }})"
                            class="ml-auto inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-medium text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:text-gray-500 dark:hover:bg-gray-700 dark:hover:text-gray-300"
                        >
                            <x-heroicon-o-x-mark class="h-3.5 w-3.5" />
                            {{ __('Dismiss') }}
                        </button>
                    </div>
                </div>
            @endforeach
        </div>

        <p class="mt-4 text-center text-xs text-gray-400 dark:text-gray-500">
            {{ __('Showing :count post ideas. Review, copy, and publish manually — Greplio never auto-publishes.', ['count' => $ideas->count()]) }}
        </p>
    @endif
</div>
