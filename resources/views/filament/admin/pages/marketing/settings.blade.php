<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        <x-filament::section>
            <x-slot name="heading">{{ __('Brand') }}</x-slot>
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block">
                    <span class="text-sm">{{ __('Brand') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="text" wire:model="data.brand_name" /></x-filament::input.wrapper>
                </label>
                <label class="block">
                    <span class="text-sm">{{ __('Website') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="url" wire:model="data.website_url" /></x-filament::input.wrapper>
                </label>
                <label class="block">
                    <span class="text-sm">{{ __('Primary CTA') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="text" wire:model="data.primary_cta" /></x-filament::input.wrapper>
                </label>
                <label class="block">
                    <span class="text-sm">{{ __('Primary CTA URL') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="url" wire:model="data.primary_cta_url" /></x-filament::input.wrapper>
                </label>
                <label class="block sm:col-span-2">
                    <span class="text-sm">{{ __('Positioning') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="text" wire:model="data.positioning" /></x-filament::input.wrapper>
                </label>
                <label class="block sm:col-span-2">
                    <span class="text-sm">{{ __('Primary promise') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="text" wire:model="data.promise" /></x-filament::input.wrapper>
                </label>
                <label class="block sm:col-span-2">
                    <span class="text-sm">{{ __('Audience (one per line)') }}</span>
                    <x-filament::input.wrapper class="mt-1">
                        <textarea wire:model="data.audience" rows="5" class="w-full border-0 bg-transparent p-2 text-sm"></textarea>
                    </x-filament::input.wrapper>
                </label>
                <label class="block sm:col-span-2">
                    <span class="text-sm">{{ __('Tone (comma separated)') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="text" wire:model="data.tone" /></x-filament::input.wrapper>
                </label>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('Content & automation') }}</x-slot>
            <div class="grid gap-4 sm:grid-cols-2">
                <label class="block">
                    <span class="text-sm">{{ __('Social frequency (every X days)') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="number" min="1" max="30" wire:model="data.social_frequency_days" /></x-filament::input.wrapper>
                </label>
                <label class="block">
                    <span class="text-sm">{{ __('Preferred posting time') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="time" wire:model="data.social_preferred_time" /></x-filament::input.wrapper>
                </label>
                <label class="block">
                    <span class="text-sm">{{ __('Approval mode') }}</span>
                    <x-filament::input.wrapper class="mt-1">
                        <x-filament::input.select wire:model="data.social_approval_mode">
                            <option value="draft_for_review">{{ __('Draft for review') }}</option>
                            <option value="auto_publish">{{ __('Auto schedule/publish') }}</option>
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <label class="block">
                    <span class="text-sm">{{ __('Duplicate-topic window (days)') }}</span>
                    <x-filament::input.wrapper class="mt-1"><x-filament::input type="number" min="1" max="365" wire:model="data.duplicate_window_days" /></x-filament::input.wrapper>
                </label>
                <label class="block">
                    <span class="text-sm">{{ __('Timezone') }}</span>
                    <x-filament::input.wrapper class="mt-1">
                        <x-filament::input.select wire:model="data.timezone">
                            @foreach ($this->timezones() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <div class="space-y-3">
                    <label class="flex items-center gap-3">
                        <x-filament::input.checkbox wire:model="data.social_automation_enabled" />
                        <span class="text-sm">{{ __('Social automation enabled') }}</span>
                    </label>
                    <label class="flex items-center gap-3">
                        <x-filament::input.checkbox wire:model="data.social_image_generation" />
                        <span class="text-sm">{{ __('Generate images with AI') }}</span>
                    </label>
                    <label class="flex items-center gap-3">
                        <x-filament::input.checkbox wire:model="data.social_pillar_rotation" />
                        <span class="text-sm">{{ __('Rotate content pillars') }}</span>
                    </label>
                    <label class="flex items-center gap-3">
                        <x-filament::input.checkbox wire:model="data.blog_social_promotion" />
                        <span class="text-sm">{{ __('Promote new blog articles on social') }}</span>
                    </label>
                </div>
            </div>
            <div class="mt-4">
                <span class="text-sm">{{ __('Enabled platforms') }}</span>
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach (\App\Constants\MarketingPlatform::cases() as $platform)
                        <label class="flex items-center gap-2">
                            <x-filament::input.checkbox wire:model="data.social_enabled_platforms" value="{{ $platform->value }}" />
                            <span class="text-sm">{{ $platform->label() }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        </x-filament::section>

        <x-filament::button type="submit">{{ __('Save settings') }}</x-filament::button>
    </form>

    <x-filament::section>
        <x-slot name="heading">{{ __('AI and provider status') }}</x-slot>
        <x-slot name="description">{{ __('Configuration indicators only. API keys never appear in the panel.') }}</x-slot>
        <div class="space-y-2 text-sm">
            @foreach ($this->providerStatus() as $key => [$label, $ok])
                <div class="flex items-center justify-between gap-3">
                    <span>{{ \Illuminate\Support\Str::headline($key) }}</span>
                    <span class="flex items-center gap-2">
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</span>
                        <x-filament::badge :color="$ok ? 'success' : 'danger'">{{ $ok ? '✓' : '✗' }}</x-filament::badge>
                    </span>
                </div>
            @endforeach
        </div>
        <div class="mt-4">
            <x-filament::button color="danger" wire:click="pause" wire:confirm="{{ __('Pause all autonomous marketing generation?') }}">
                {{ __('Pause automation') }}
            </x-filament::button>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Approved Greplio facts') }}</x-slot>
        <x-slot name="description">{{ __('AI may only explain the product using these verified facts.') }}</x-slot>
        <ul class="list-inside list-disc space-y-1 text-sm">
            @foreach ($this->facts() as $fact)
                <li class="{{ $fact->enabled ? '' : 'text-gray-400 line-through' }}">{{ $fact->fact }}</li>
            @endforeach
        </ul>
        <a class="mt-3 inline-block text-sm underline" href="{{ \App\Filament\Admin\Resources\MarketingProductFacts\MarketingProductFactResource::getUrl() }}">
            {{ __('Manage approved facts') }}
        </a>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Claim safety') }}</x-slot>
        <x-slot name="description">{{ __('Generated content matching these hard claims never auto-publishes.') }}</x-slot>
        <ul class="list-inside list-disc space-y-1 text-sm">
            @foreach ($this->claims() as $claim)
                <li class="{{ $claim->enabled ? '' : 'text-gray-400 line-through' }}">{{ $claim->claim }}</li>
            @endforeach
        </ul>
        <a class="mt-3 inline-block text-sm underline" href="{{ \App\Filament\Admin\Resources\MarketingForbiddenClaims\MarketingForbiddenClaimResource::getUrl() }}">
            {{ __('Manage forbidden claims') }}
        </a>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Content pillars') }}</x-slot>
        <div class="flex flex-wrap gap-2">
            @foreach ($this->pillars() as $pillar)
                <x-filament::badge :color="$pillar->enabled ? 'gray' : 'danger'">
                    {{ $pillar->name }} · {{ $pillar->weight }}
                </x-filament::badge>
            @endforeach
        </div>
        <a class="mt-3 inline-block text-sm underline" href="{{ \App\Filament\Admin\Resources\MarketingContentPillars\MarketingContentPillarResource::getUrl() }}">
            {{ __('Manage content pillars') }}
        </a>
    </x-filament::section>
</x-filament-panels::page>
