<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        <x-filament::section>
            <x-slot name="heading">{{ __('Blog automation') }}</x-slot>
            <x-slot name="description">
                {{ __('Articles are generated into the existing Blog → Blog Posts area. Draft for review is recommended until the voice is tuned.') }}
            </x-slot>

            <div class="grid gap-4 sm:grid-cols-2">
                <label class="flex items-center gap-3">
                    <x-filament::input.checkbox wire:model="data.blog_automation_enabled" />
                    <span class="text-sm">{{ __('Enable blog automation') }}</span>
                </label>

                <label class="block">
                    <span class="text-sm">{{ __('Frequency (every X days)') }}</span>
                    <x-filament::input.wrapper class="mt-1">
                        <x-filament::input type="number" min="1" max="30" wire:model="data.blog_frequency_days" />
                    </x-filament::input.wrapper>
                </label>

                <label class="block">
                    <span class="text-sm">{{ __('Approval') }}</span>
                    <x-filament::input.wrapper class="mt-1">
                        <x-filament::input.select wire:model="data.blog_approval_mode">
                            <option value="draft_for_review">{{ __('Draft for review') }}</option>
                            <option value="auto_publish">{{ __('Auto publish') }}</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>

                <label class="block">
                    <span class="text-sm">{{ __('Preferred publish time') }}</span>
                    <x-filament::input.wrapper class="mt-1">
                        <x-filament::input type="time" wire:model="data.blog_preferred_time" />
                    </x-filament::input.wrapper>
                </label>

                <label class="flex items-center gap-3">
                    <x-filament::input.checkbox wire:model="data.blog_cover_image" />
                    <span class="text-sm">{{ __('Generate cover image') }}</span>
                </label>

                <label class="flex items-center gap-3">
                    <x-filament::input.checkbox wire:model="data.blog_social_promotion" />
                    <span class="text-sm">{{ __('Generate one social promotion per published article') }}</span>
                </label>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('Global pause') }}</x-slot>
            <x-slot name="description">
                {{ __('Pausing stops new autonomous work (social and blog). Already-scheduled remote posts are not cancelled.') }}
            </x-slot>
            <label class="flex items-center gap-3">
                <x-filament::input.checkbox wire:model="data.automation_paused" />
                <span class="text-sm">{{ __('Pause all marketing automation') }}</span>
            </label>
        </x-filament::section>

        <x-filament::button type="submit">{{ __('Save') }}</x-filament::button>
    </form>

    <x-filament::section>
        <x-slot name="heading">{{ __('Content pillars available to blog generation') }}</x-slot>
        <div class="flex flex-wrap gap-2">
            @foreach ($this->pillars() as $pillar)
                <x-filament::badge :color="$pillar->enabled ? 'gray' : 'danger'">
                    {{ $pillar->name }}
                </x-filament::badge>
            @endforeach
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Recent blog articles') }}</x-slot>
        <div class="divide-y divide-gray-200 dark:divide-white/10">
            @forelse ($this->recentArticles() as $article)
                <div class="flex items-center justify-between gap-3 py-2 text-sm">
                    <a class="underline" href="{{ \App\Filament\Admin\Resources\BlogPosts\BlogPostResource::getUrl('edit', ['record' => $article]) }}">
                        {{ \Illuminate\Support\Str::limit($article->title, 70) }}
                    </a>
                    <x-filament::badge :color="$article->is_published ? 'success' : 'gray'">
                        {{ $article->is_published ? __('Published') : __('Draft') }}
                    </x-filament::badge>
                </div>
            @empty
                <p class="py-2 text-sm text-gray-500 dark:text-gray-400">{{ __('No articles yet.') }}</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
