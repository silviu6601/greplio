<x-filament-panels::page>
    @php($rows = $this->managerRows())

    <x-filament::section>
        <x-slot name="heading">{{ __('Connected businesses') }}</x-slot>
        <x-slot name="description">{{ __('This operational view is separate from shared intelligence management. No external Google write is available in Phase 4.') }}</x-slot>

        <div class="space-y-4">
            @forelse ($rows as $row)
                <article wire:key="business-manager-{{ $row['location']->getKey() }}" class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-lg font-bold text-gray-950 dark:text-white">{{ $row['location']->name }}</h2>
                                <x-filament::badge :color="$row['state']->status === 'active' ? 'success' : 'warning'">
                                    {{ ucfirst($row['state']->status) }}
                                </x-filament::badge>
                                <x-filament::badge color="gray">
                                    {{ __('Assessment') }}: {{ str_replace('_', ' ', ucfirst($row['state']->assessment_status)) }}
                                </x-filament::badge>
                            </div>
                            <p class="greplio-supporting mt-1">
                                {{ $row['location']->tenant?->name }} · {{ $row['location']->formattedGoogleAddress() }}
                            </p>
                            <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2 xl:grid-cols-6">
                                <div><dt class="font-semibold">{{ __('Last success') }}</dt><dd>{{ $row['state']->last_successful_assessment_at?->toDateTimeString() ?? __('Never') }}</dd></div>
                                <div><dt class="font-semibold">{{ __('Next assessment') }}</dt><dd>{{ $row['state']->next_assessment_at?->toDateTimeString() ?? __('Not scheduled') }}</dd></div>
                                <div><dt class="font-semibold">{{ __('Facts') }}</dt><dd>{{ $row['fact_count'] }}</dd></div>
                                <div><dt class="font-semibold">{{ __('Estimated AI cost') }}</dt><dd>${{ number_format($row['cost'], 4) }}</dd></div>
                                <div><dt class="font-semibold">{{ __('Profile/provider cost') }}</dt><dd>${{ number_format($row['profile_cost'], 4) }}</dd></div>
                                <div><dt class="font-semibold">{{ __('Tokens') }}</dt><dd>{{ number_format($row['input_tokens']) }} / {{ number_format($row['output_tokens']) }}</dd></div>
                            </dl>
                            <div class="mt-3 flex flex-wrap gap-2">
                                @foreach ($row['provenance'] as $source => $count)
                                    <x-filament::badge color="gray">{{ str_replace('_', ' ', $source) }}: {{ $count }}</x-filament::badge>
                                @endforeach
                            </div>
                        </div>

                        <div class="flex w-full flex-col gap-2 sm:flex-row lg:w-auto">
                            <x-filament::button wire:click="downloadOriginals({{ $row['location']->getKey() }})" icon="heroicon-o-arrow-down-tray" color="gray" size="sm">
                                {{ __('Original responses') }}
                            </x-filament::button>
                            <x-filament::button wire:click="requestProfileAudit({{ $row['location']->getKey() }})" icon="heroicon-o-magnifying-glass-circle" color="gray" size="sm">
                                {{ __('Profile review') }}
                            </x-filament::button>
                            <x-filament::button wire:click="retryAssessment({{ $row['location']->getKey() }})" icon="heroicon-o-arrow-path" size="sm">
                                {{ __('Retry assessment') }}
                            </x-filament::button>
                            <x-filament::button
                                wire:click="togglePause({{ $row['location']->getKey() }})"
                                wire:loading.attr="disabled"
                                wire:target="togglePause"
                                color="gray"
                                size="sm"
                                data-testid="toggle-manager"
                            >
                                {{ $row['state']->status === 'active' ? __('Pause manager') : __('Resume manager') }}
                            </x-filament::button>
                        </div>
                    </div>

                    @if ($row['plan'])
                        <div class="mt-4 grid gap-3 lg:grid-cols-2">
                            <div class="rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                                <h3 class="font-semibold">{{ __('Current growth plan') }} v{{ $row['plan']->version }}</h3>
                                <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $row['plan']->summary }}</p>
                                @if (is_array($row['plan']->next_action))
                                    <p class="mt-2 text-sm font-semibold">{{ __('Next') }}: {{ data_get($row['plan']->next_action, 'purpose', data_get($row['plan']->next_action, 'why_it_matters', __('No immediate action'))) }}</p>
                                @endif
                            </div>
                            <div class="rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                                <h3 class="font-semibold">{{ __('Provenance and versions') }}</h3>
                                <p class="mt-1 text-sm">{{ __('Verified provider, customer-confirmed, public-observation, AI-hypothesis and unknown facts remain distinct.') }}</p>
                                <p class="greplio-supporting mt-2">
                                    {{ __('Prompt') }}: {{ $row['assessment']?->ai_brain_prompt_id ? '#'.$row['assessment']->ai_brain_prompt_id.' v'.$row['assessment']->prompt_version : __('None') }}
                                    · {{ __('Knowledge') }}: {{ $row['assessment']?->ai_brain_prompt_id ? '#'.$row['assessment']->ai_knowledge_version_id.' v'.$row['assessment']->knowledge_version : __('None') }}
                                </p>
                            </div>
                            <div class="rounded-lg bg-gray-50 p-3 dark:bg-white/5 lg:col-span-2">
                                <h3 class="font-semibold">{{ __('Proposed actions') }}</h3>
                                <ul class="mt-2 space-y-2 text-sm">
                                    @foreach ($row['actions'] as $action)
                                        <li class="flex flex-wrap items-center gap-2">
                                            <span class="font-medium">{{ $action->priority }}. {{ $action->title }}</span>
                                            <x-filament::badge color="gray">{{ str_replace('_', ' ', $action->status) }}</x-filament::badge>
                                            <span class="text-gray-600 dark:text-gray-300">{{ $action->purpose }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    @endif

                    @if ($row['profile_audit'])
                        <div class="mt-3 rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-semibold">{{ __('Profile optimization') }}</h3>
                                <x-filament::badge color="gray">{{ str_replace('_', ' ', ucfirst($row['profile_audit']->status)) }}</x-filament::badge>
                            </div>
                            <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $row['profile_audit']->summary ?? __('No summary yet.') }}</p>
                            @if ($row['profile_actions']->isNotEmpty())
                                <ul class="mt-3 divide-y divide-gray-200 border-y border-gray-200 text-sm dark:divide-white/10 dark:border-white/10">
                                    @foreach ($row['profile_actions'] as $profileAction)
                                        <li wire:key="admin-profile-action-{{ $profileAction->id }}" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                                            <div>
                                                <p class="font-semibold">{{ $profileAction->title }}</p>
                                                <p class="text-gray-600 dark:text-gray-300">{{ str_replace('_', ' ', ucfirst($profileAction->status)) }} · {{ $profileAction->risk_level }}</p>
                                            </div>
                                            @if ($profileAction->status === 'approved')
                                                <x-filament::button wire:click="executeProfileAction({{ $profileAction->id }})" wire:loading.attr="disabled" icon="heroicon-o-play" size="sm">
                                                    {{ __('Apply approved change') }}
                                                </x-filament::button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @endif

                    @if ($row['request'])
                        <div class="mt-3 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-900 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                            {{ __('Pending customer request') }}: {{ $row['request']->reason }}
                        </div>
                    @endif

                    @if ($row['state']->last_error_message)
                        <div class="mt-3 rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-800 dark:border-danger-500/30 dark:bg-danger-500/10 dark:text-danger-200">
                            <strong>{{ __('Last error') }}:</strong> {{ $row['state']->last_error_message }}
                        </div>
                    @endif
                </article>
            @empty
                <p class="greplio-supporting">{{ __('No connected Google businesses are available.') }}</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
