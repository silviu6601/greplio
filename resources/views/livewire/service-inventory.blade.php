<div class="space-y-4">
    <div class="greplio-card p-4">
        <h3 class="greplio-item-title">{{ __('Services') }}</h3>
        <p class="greplio-supporting">{{ __('Confirm each service you really offer. I never add one without your yes, and a confirmation prepares the exact profile change for your review.') }}</p>
        <p class="greplio-body font-semibold" role="status">
            {{ trans_choice(':count service decision needs your answer|:count service decisions need your answer', $sections['suggested']->count()) }}
            ·
            {{ trans_choice(':count prepared change is waiting for your approval|:count prepared changes are waiting for your approval', $sections['prepared']->count()) }}
        </p>

        @foreach ([
            'configured' => __('Currently on Google'),
            'offered' => __('Services you offer that are not yet on Google'),
            'suggested' => __('Suggested services requiring your confirmation'),
        ] as $group => $label)
            <h4 class="mt-4 text-sm font-semibold text-gray-600 dark:text-gray-300">{{ $label }}</h4>
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @forelse ($sections[$group] as $item)
                    <li class="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 py-2">
                        <div class="min-w-0">
                            <p class="font-semibold text-gray-950 dark:text-white">{{ $item['name'] }}</p>
                            <p class="greplio-supporting">{{ $item['source_label'] }}@if ($item['service_type_id']) · {{ $item['service_type_id'] }}@endif</p>
                            @if (! empty($item['alternate_names']))
                                <p class="greplio-supporting">{{ __('Also seen as:') }} {{ implode(', ', $item['alternate_names']) }}</p>
                            @endif
                        </div>
                        @if ($canManage && $group === 'suggested')
                            <div class="flex flex-wrap gap-2">
                                <x-filament::button size="sm" color="success" wire:click="confirm('{{ $item['name'] }}')">{{ __('Confirm') }}</x-filament::button>
                                <x-filament::button size="sm" color="gray" wire:click="decline('{{ $item['name'] }}')">{{ __('Decline') }}</x-filament::button>
                                <x-filament::button size="sm" color="gray" wire:click="unsure('{{ $item['name'] }}')">{{ __('Not sure') }}</x-filament::button>
                            </div>
                        @elseif ($canManage && $group === 'offered')
                            <x-filament::button size="sm" color="gray" wire:click="decline('{{ $item['name'] }}')">{{ __('Decline') }}</x-filament::button>
                        @endif
                    </li>
                @empty
                    <li class="py-2 greplio-body">{{ __('Nothing here yet.') }}</li>
                @endforelse
            </ul>
        @endforeach

        @if ($sections['prepared']->isNotEmpty())
            <h4 class="mt-4 text-sm font-semibold text-gray-600 dark:text-gray-300">{{ __('Prepared changes awaiting your approval') }}</h4>
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($sections['prepared'] as $action)
                    <li class="py-2">
                        <p class="font-semibold text-gray-950 dark:text-white">{{ $action->title }}</p>
                        <p class="greplio-supporting">{{ $action->purpose }}</p>
                        <x-filament::link :href="\App\Filament\Dashboard\Pages\ProfileOptimization::getUrl(['location' => $location->id])" class="min-h-11">{{ __('Review and approve') }}</x-filament::link>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($canManage)
            <div class="mt-3 flex flex-col gap-2 sm:flex-row sm:items-end">
                <x-filament::input.wrapper class="w-full">
                    <x-filament::input type="text" wire:model="newService" :placeholder="__('Add another service you offer')" />
                </x-filament::input.wrapper>
                <x-filament::button wire:click="add" class="min-h-11">{{ __('Add service') }}</x-filament::button>
            </div>
        @endif
    </div>
</div>
