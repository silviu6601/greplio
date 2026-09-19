<div>
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-filament::section>
            <x-slot name="heading">
                {{ __('Content sources') }}
            </x-slot>
            <x-slot name="description">
                {{ __('Business information, photos and ideas Greplio can use when creating content.') }}
            </x-slot>

            @if (($sources['available'] ?? 0) === 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Add information about your business so Greplio can create more accurate content.') }}
                </p>
            @else
                <p class="text-2xl font-semibold">{{ $sources['available'] }} {{ __('available') }}</p>
                @if (($sources['use_soon'] ?? 0) > 0)
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $sources['use_soon'] }} {{ __('use soon') }}</p>
                @endif
            @endif

            <div class="mt-4 flex flex-wrap gap-2">
                <x-filament::button :href="$sourcesUrl" tag="a">
                    {{ __('View content sources') }}
                </x-filament::button>
                <x-filament::button :href="$addSourceUrl" tag="a" color="gray">
                    {{ __('Add source') }}
                </x-filament::button>
                <x-filament::button :href="$businessFactsUrl" tag="a" color="gray" size="sm">
                    {{ __('Business facts') }}
                </x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">
                {{ __('Content Ideas') }}
            </x-slot>
            <x-slot name="description">
                {{ __('What to post next, grounded in your business, customers and local context.') }}
            </x-slot>

            @if (($suggestions['best'] ?? 0) === 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('Greplio is preparing content ideas for your locations.') }}
                </p>
            @else
                <p class="text-2xl font-semibold">{{ $suggestions['best'] }} {{ __('content ideas') }}</p>
                @if (($suggestions['needs_verification'] ?? 0) > 0)
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $suggestions['needs_verification'] }} {{ __('need verification') }}</p>
                @endif
            @endif

            <div class="mt-4">
                <x-filament::button :href="$suggestionsUrl" tag="a">
                    {{ __('View content ideas') }}
                </x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">
                {{ __('Posts') }}
            </x-slot>
            <x-slot name="description">
                {{ __('Draft, review, schedule and publish Google Business Profile posts.') }}
            </x-slot>

            @if (($posts['drafts'] ?? 0) === 0 && ($posts['ready'] ?? 0) === 0 && ($posts['scheduled'] ?? 0) === 0 && ($posts['published'] ?? 0) === 0)
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('No Google posts yet.') }}
                </p>
            @else
                <p class="text-2xl font-semibold">
                    {{ $posts['drafts'] }} {{ __('drafts') }} · {{ $posts['ready'] }} {{ __('ready') }}
                </p>
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ $posts['scheduled'] }} {{ __('scheduled') }} · {{ $posts['published'] }} {{ __('published') }}
                </p>
            @endif

            <div class="mt-4 flex flex-wrap gap-2">
                <x-filament::button :href="$postsUrl" tag="a">
                    {{ __('View posts') }}
                </x-filament::button>
                <x-filament::button :href="$createPostUrl" tag="a" color="gray">
                    {{ __('Create post') }}
                </x-filament::button>
            </div>
        </x-filament::section>
    </div>

    <div class="mt-6 rounded-xl border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
        <p class="text-sm font-medium text-gray-700 dark:text-gray-300">
            {{ __('How Google Content works') }}
        </p>
        <ol class="mt-2 list-decimal space-y-1 pl-5 text-sm text-gray-600 dark:text-gray-400">
            <li>{{ __('Add accurate sources') }}</li>
            <li>{{ __('Review Greplio suggestions') }}</li>
            <li>{{ __('Create and publish posts') }}</li>
        </ol>
    </div>
</div>
