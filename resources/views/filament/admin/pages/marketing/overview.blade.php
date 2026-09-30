<x-filament-panels::page>
    @php($snapshot = $this->snapshot())

    <x-filament::section>
        <x-slot name="heading">{{ __('Marketing automation') }}</x-slot>
        <x-slot name="description">{{ __('Greplio promotes itself from this panel. Draft for review is the recommended starting mode.') }}</x-slot>

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['label' => __('Draft posts'), 'value' => $snapshot['draft_count'], 'hint' => __('Waiting for review')],
                ['label' => __('Scheduled'), 'value' => $snapshot['scheduled_count'], 'hint' => __('In the queue')],
                ['label' => __('Published this month'), 'value' => $snapshot['published_this_month'], 'hint' => __('Live on a platform')],
                ['label' => __('Needs attention / failed'), 'value' => $snapshot['failed_count'], 'hint' => __('Retry or fix')],
            ] as $card)
                <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="text-sm text-gray-500 dark:text-gray-400">{{ $card['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $card['value'] }}</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">{{ $card['hint'] }}</div>
                </div>
            @endforeach
        </div>

        <div class="mt-6 grid gap-4 sm:grid-cols-2">
            <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                <div class="text-sm font-medium">{{ __('Social automation') }}</div>
                <div class="mt-1">
                    <x-filament::badge :color="$snapshot['social_automation'] ? 'success' : 'gray'">
                        {{ $snapshot['social_automation'] ? __('ON') : __('OFF') }}
                    </x-filament::badge>
                </div>
                <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Next due') }}: {{ $snapshot['next_social_due']->timezone($snapshot['settings']->resolvedTimezone())->format('Y-m-d H:i') }}
                </div>
            </div>
            <div class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                <div class="text-sm font-medium">{{ __('Blog automation') }}</div>
                <div class="mt-1">
                    <x-filament::badge :color="$snapshot['blog_automation'] ? 'success' : 'gray'">
                        {{ $snapshot['blog_automation'] ? __('ON') : __('OFF') }}
                    </x-filament::badge>
                </div>
                <div class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Next due') }}: {{ $snapshot['next_blog_due']->timezone($snapshot['settings']->resolvedTimezone())->format('Y-m-d H:i') }}
                </div>
            </div>
        </div>

        @if ($snapshot['settings']->automation_paused)
            <div class="mt-4">
                <x-filament::badge color="danger">{{ __('Automation paused') }}</x-filament::badge>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Connected channels') }}</x-slot>
        <x-slot name="description">{{ __('Managed through bundle.social. Connect or refresh accounts from Social accounts.') }}</x-slot>

        @forelse ($snapshot['connected_channels'] as $account)
            <div class="flex items-center gap-3 py-2">
                <x-filament::badge color="success">{{ $account->platformLabel() }}</x-filament::badge>
                <span class="text-sm">{{ $account->name ?: $account->handle ?: $account->remote_id }}</span>
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ $account->last_synced_at?->diffForHumans() }}</span>
            </div>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No connected marketing accounts yet.') }}</p>
        @endforelse
    </x-filament::section>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-filament::section>
            <x-slot name="heading">{{ __('Next up') }}</x-slot>
            <div class="space-y-3 text-sm">
                <div>
                    <div class="font-medium">{{ __('Next social post') }}</div>
                    @if ($snapshot['next_social'])
                        <div>{{ $snapshot['next_social']->internal_title }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400">
                            {{ $snapshot['next_social']->scheduled_at?->timezone($snapshot['settings']->resolvedTimezone())->format('Y-m-d H:i') }}
                        </div>
                    @else
                        <div class="text-gray-500 dark:text-gray-400">{{ __('No scheduled social post') }}</div>
                    @endif
                </div>
                <div>
                    <div class="font-medium">{{ __('Latest blog article') }}</div>
                    @if ($snapshot['next_blog'])
                        <div>{{ $snapshot['next_blog']->title }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400">
                            {{ $snapshot['next_blog']->published_at
                                ? \Illuminate\Support\Carbon::parse($snapshot['next_blog']->published_at)->format('Y-m-d')
                                : null }}
                        </div>
                    @else
                        <div class="text-gray-500 dark:text-gray-400">{{ __('No published article yet') }}</div>
                    @endif
                </div>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('Provider health') }}</x-slot>
            <x-slot name="description">{{ __('Configuration only — no paid provider call is made on this page.') }}</x-slot>
            <div class="space-y-2 text-sm">
                @foreach ($this->providerHealth() as $check)
                    <div class="flex items-center justify-between gap-3">
                        <span>{{ $check['label'] }}</span>
                        <span class="flex items-center gap-2">
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ $check['detail'] }}</span>
                            <x-filament::badge :color="$check['ok'] ? 'success' : 'danger'">
                                {{ $check['ok'] ? '✓' : '✗' }}
                            </x-filament::badge>
                        </span>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-filament::section>
            <x-slot name="heading">{{ __('Recent publishing activity') }}</x-slot>
            <div class="space-y-2 text-sm">
                @forelse ($snapshot['recent_activity'] as $post)
                    <div class="flex items-center justify-between gap-3">
                        <a class="underline" href="{{ \App\Filament\Admin\Resources\MarketingPosts\MarketingPostResource::getUrl('edit', ['record' => $post]) }}">
                            {{ \Illuminate\Support\Str::limit($post->internal_title, 48) }}
                        </a>
                        <x-filament::badge color="gray">{{ $post->statusEnum()->label() }}</x-filament::badge>
                    </div>
                @empty
                    <p class="text-gray-500 dark:text-gray-400">{{ __('No marketing posts yet.') }}</p>
                @endforelse
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('Recent blog articles') }}</x-slot>
            <div class="space-y-2 text-sm">
                @forelse ($snapshot['recent_blog'] as $article)
                    <div class="flex items-center justify-between gap-3">
                        <span>{{ \Illuminate\Support\Str::limit($article->title, 48) }}</span>
                        <x-filament::badge :color="$article->is_published ? 'success' : 'gray'">
                            {{ $article->is_published ? __('Published') : __('Draft') }}
                        </x-filament::badge>
                    </div>
                @empty
                    <p class="text-gray-500 dark:text-gray-400">{{ __('No articles yet.') }}</p>
                @endforelse
            </div>
        </x-filament::section>
    </div>

    <x-filament::section>
        <x-slot name="heading">{{ __('Recent social performance') }}</x-slot>
        <x-slot name="description">{{ __('Metrics come from bundle.social and are stored per platform. Unlike metrics are never merged.') }}</x-slot>
        <div class="space-y-3 text-sm">
            @forelse ($snapshot['recent_performance'] as $post)
                <div>
                    <div class="font-medium">{{ $post->internal_title }}</div>
                    <div class="mt-1 flex flex-wrap gap-2 text-xs text-gray-500 dark:text-gray-400">
                        @forelse ($post->analyticsSnapshots as $snapshotRow)
                            @php($metrics = (array) $snapshotRow->metrics)
                            <span class="rounded border border-gray-200 px-2 py-1 dark:border-white/10">
                                {{ $snapshotRow->platform }} · {{ $snapshotRow->window }} ·
                                {{ collect($metrics)->map(fn ($value, $key) => $key.' '.$value)->implode(', ') ?: __('no metrics yet') }}
                            </span>
                        @empty
                            <span>{{ __('No analytics captured yet.') }}</span>
                        @endforelse
                    </div>
                </div>
            @empty
                <p class="text-gray-500 dark:text-gray-400">{{ __('No published posts yet.') }}</p>
            @endforelse
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Actions') }}</x-slot>
        <div class="flex flex-wrap gap-3">
            <x-filament::button tag="a" :href="$this->createPostUrl()" icon="heroicon-o-plus">
                {{ __('Create post') }}
            </x-filament::button>
            <x-filament::button tag="a" color="gray" :href="$this->postsUrl()" icon="heroicon-o-sparkles">
                {{ __('Social posts') }}
            </x-filament::button>
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Admin\Pages\Marketing\ContentCalendar::getUrl()" icon="heroicon-o-calendar-days">
                {{ __('Content calendar') }}
            </x-filament::button>
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Admin\Pages\Marketing\Settings::getUrl()" icon="heroicon-o-cog-6-tooth">
                {{ __('Marketing settings') }}
            </x-filament::button>
        </div>
        <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
            {{ __('Daily AI usage') }}:
            {{ __('social') }} {{ $snapshot['cost_usage']['social_used'] }}/{{ $snapshot['cost_usage']['social_limit'] }},
            {{ __('blog') }} {{ $snapshot['cost_usage']['blog_used'] }}/{{ $snapshot['cost_usage']['blog_limit'] }},
            {{ __('images') }} {{ $snapshot['cost_usage']['image_used'] }}/{{ $snapshot['cost_usage']['image_limit'] }}
        </p>
    </x-filament::section>
</x-filament-panels::page>
