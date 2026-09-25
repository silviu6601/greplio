<x-filament-widgets::widget>
    @php
        $activation = $this->activation();
    @endphp

    @if ($activation !== null)
        @php
            $complete = (bool) $activation['is_active'];
            $steps = $activation['steps'];
            $done = (int) $activation['completed_steps'];
            $total = max(1, (int) $activation['total_steps']);
            $percent = (int) round(($done / $total) * 100);
            $responsible = $activation['responsible_person'];
            $notifications = $activation['notifications'];
            $sync = $activation['sync'];
            $headline = match ($activation['state']) {
                'active' => $sync['message'],
                'ready_for_first_value' => __('Greplio found real results for your locations. Review your first actions below.'),
                default => $sync['message'],
            };
        @endphp

        <x-filament::section>
            <div class="space-y-5" data-greplio-activation-home data-activation-state="{{ $activation['state'] }}">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div class="min-w-0">
                        <span
                            class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 {{ $complete ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20' : 'bg-teal-50 text-teal-800 ring-teal-600/20 dark:bg-teal-500/10 dark:text-teal-200 dark:ring-teal-400/20' }}"
                            data-activation-state-label
                        >
                            {{ $activation['label'] }}
                        </span>
                        <h2 class="mt-2 text-xl font-semibold text-gray-950 dark:text-white">
                            {{ $complete ? __('Greplio is monitoring your business') : __('Get Greplio working for you') }}
                        </h2>
                        <p class="mt-2 max-w-3xl text-sm text-gray-700 dark:text-gray-300">
                            {{ $headline }}
                        </p>
                    </div>

                    <div class="w-full max-w-xs shrink-0 rounded-lg bg-gray-50 p-3 text-sm text-gray-700 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-200 dark:ring-gray-800">
                        <div class="flex items-center justify-between gap-3">
                            <span class="font-medium">{{ __('Setup progress') }}</span>
                            <span data-activation-progress>{{ __(':completed of :total complete', ['completed' => $done, 'total' => $total]) }}</span>
                        </div>
                        <div class="mt-2 h-2 rounded-full bg-white ring-1 ring-gray-200 dark:bg-gray-900 dark:ring-gray-800" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}">
                            <div class="h-2 rounded-full bg-teal-600" style="width: {{ $percent }}%"></div>
                        </div>
                    </div>
                </div>

                <ol class="grid gap-2 md:grid-cols-2 xl:grid-cols-4">
                    @foreach ($steps as $step)
                        <li class="rounded-md px-3 py-2.5 ring-1 {{ $step['current'] ? 'bg-teal-50 ring-teal-200 dark:bg-teal-500/10 dark:ring-teal-400/20' : 'bg-white ring-gray-200 dark:bg-gray-900 dark:ring-gray-800' }}">
                            <div class="flex items-start gap-2">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold {{ $step['completed'] ? 'bg-emerald-600 text-white' : ($step['current'] ? 'bg-teal-600 text-white' : 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400') }}">
                                    {{ $loop->iteration }}
                                </span>
                                <div class="min-w-0">
                                    <p class="text-sm font-medium text-gray-950 dark:text-white">{{ $step['label'] }}</p>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $step['description'] }}</p>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>

                @if (($activation['monitoring'] ?? []) !== [])
                    <div class="border-t border-gray-200 pt-4 dark:border-gray-800">
                        <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Monitoring status') }}</p>
                        <ul class="mt-2 divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($activation['monitoring'] as $row)
                                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                                    <div class="min-w-0">
                                        <span class="text-sm font-medium text-gray-950 dark:text-white">{{ $row['location_name'] }}</span>
                                        <span class="ml-2 inline-flex rounded-full px-2 py-0.5 text-xs font-medium ring-1 {{ $row['state'] === 'monitored' ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200' : ($row['state'] === 'needs_attention' ? 'bg-amber-50 text-amber-800 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200' : 'bg-gray-100 text-gray-600 ring-gray-300/60 dark:bg-gray-800 dark:text-gray-300') }}">{{ $row['label'] }}</span>
                                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $row['message'] }}</p>
                                    </div>
                                    <a href="{{ $row['action_url'] }}" class="text-sm font-medium text-teal-700 hover:underline dark:text-teal-300">{{ $row['action_label'] }}</a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (($activation['first_actions'] ?? []) !== [])
                    <div class="border-t border-gray-200 pt-4 dark:border-gray-800" data-activation-first-actions>
                        <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Your first actions') }}</p>
                        <ul class="mt-2 divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($activation['first_actions'] as $action)
                                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                                    <div class="min-w-0">
                                        <p class="text-sm font-medium text-gray-950 dark:text-white">
                                            @if ($action['location_name'] !== '')
                                                {{ $action['location_name'] }} — {{ $action['title'] }}
                                            @else
                                                {{ $action['title'] }}
                                            @endif
                                        </p>
                                        @if ($action['reason'] !== '')
                                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $action['reason'] }}</p>
                                        @endif
                                    </div>
                                    @if ($action['cta_url'] !== '')
                                        <a href="{{ $action['cta_url'] }}" class="rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">{{ $action['cta_label'] }}</a>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (! $complete)
                    <div class="grid gap-4 border-t border-gray-200 pt-4 dark:border-gray-800 lg:grid-cols-2">
                        <div>
                            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Who should get alerts?') }}</p>
                            @if ($responsible['resolved'])
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                                    {{ $responsible['name'] === null ? __('Responsible person set.') : __('Responsible: :name', ['name' => $responsible['name']]) }}
                                </p>
                            @else
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                                    {{ __('Pick the person who should receive important alerts and tasks.') }}
                                </p>
                            @endif

                            @if (($responsible['options'] ?? []) !== [])
                                <div class="mt-2 flex flex-wrap items-center gap-2">
                                    <label class="sr-only" for="greplio-activation-responsible">{{ __('Responsible person') }}</label>
                                    <select
                                        id="greplio-activation-responsible"
                                        class="fi-select-input max-w-full rounded-md border border-gray-200 bg-white px-3 py-1.5 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200"
                                        wire:model="responsiblePersonId"
                                    >
                                        @foreach ($responsible['options'] as $option)
                                            <option value="{{ $option['id'] }}">{{ $option['name'] }} ({{ $option['email'] }})</option>
                                        @endforeach
                                    </select>
                                    <x-filament::button size="sm" color="gray" wire:click="saveResponsiblePerson" type="button">
                                        {{ __('Save') }}
                                    </x-filament::button>
                                </div>
                            @endif
                        </div>

                        <div>
                            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('How should Greplio reach you?') }}</p>
                            @if ($notifications['confirmed'])
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                                    {{ $notifications['channels'] === [] ? __('Notifications are configured.') : __('Email · In-app · Mobile where available: :channels', ['channels' => implode(' · ', $notifications['channels'])]) }}
                                </p>
                            @else
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">{{ __('Turn on sensible alerts, or open the full notification settings.') }}</p>
                            @endif

                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                @if (! $notifications['confirmed'] && $notifications['can_manage'])
                                    <x-filament::button size="sm" color="gray" wire:click="useRecommendedAlertDefaults" type="button">
                                        {{ __('Use recommended alerts') }}
                                    </x-filament::button>
                                @endif
                                <a href="{{ $notifications['url'] }}" class="text-sm font-medium text-teal-700 hover:underline dark:text-teal-300">{{ __('Advanced notification settings') }}</a>
                            </div>
                        </div>
                    </div>

                    @if ((int) $activation['locations_count'] === 0 && ! $activation['can_add_location'])
                        <p class="rounded-md bg-gray-50 px-3 py-2 text-sm text-gray-700 ring-1 ring-gray-200 dark:bg-gray-950/40 dark:text-gray-300 dark:ring-gray-800" data-activation-role-notice>
                            {{ __('Ask an owner or admin to add a location.') }}
                        </p>
                    @else
                        <div class="flex flex-wrap items-center gap-3 border-t border-gray-200 pt-4 dark:border-gray-800">
                            <x-filament::button tag="a" :href="$activation['continue_url']" data-primary-onboarding-cta data-continue-setup>
                                {{ __('Continue setup') }}
                            </x-filament::button>

                            <a href="{{ $this->setupUrl() }}" class="inline-flex items-center rounded-md border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                                {{ __('View setup guide') }}
                            </a>

                            @if ($activation['can_confirm'])
                                <x-filament::button color="gray" wire:click="confirmActivation" type="button" data-activation-confirm>
                                    {{ __("I'm up and running") }}
                                </x-filament::button>
                            @endif
                        </div>
                    @endif
                @endif
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
