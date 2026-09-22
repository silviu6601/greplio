{{--
    Step 32B — compact "Review & send" readiness summary.

    Customer language only: no SMTP/Twilio/implementation wording, no internal
    rollout gate, one obvious next action for the current state.
--}}
@php
    $record ??= null;
    $summary ??= null;
    $sendingSetupUrl ??= null;
    $importUrl ??= null;
    $reviewLinkFixUrl ??= null;
    $canSchedule ??= false;

    $isReady = (bool) ($summary['is_ready'] ?? false);
    $primary = $summary['primary'] ?? null;
    $blocker = $summary['blocker'] ?? null;
    $approved = $record?->approved_at !== null;
@endphp

@if ($summary !== null)
    <div @class([
        'rounded-lg border p-4',
        'border-emerald-200 bg-emerald-50/60 dark:border-emerald-400/20 dark:bg-emerald-400/10' => $isReady,
        'border-amber-200 bg-amber-50/60 dark:border-amber-400/20 dark:bg-amber-400/10' => ! $isReady,
    ])>
        <p @class([
            'text-xs font-semibold uppercase tracking-wide',
            'text-emerald-700 dark:text-emerald-300' => $isReady,
            'text-amber-800 dark:text-amber-300' => ! $isReady,
        ])>{{ $summary['headline'] }}</p>

        <ul class="mt-3 space-y-1.5">
            @foreach ($summary['lines'] as $line)
                <li class="flex items-center gap-2 text-sm">
                    @if ($line['ready'])
                        <x-filament::icon icon="heroicon-m-check-circle" class="h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                    @else
                        <x-filament::icon icon="heroicon-m-exclamation-circle" class="h-4 w-4 shrink-0 text-amber-600 dark:text-amber-400" />
                    @endif
                    <span class="text-gray-800 dark:text-gray-200">{{ $line['label'] }}</span>
                </li>
            @endforeach
        </ul>

        @if ($blocker !== null)
            <p class="mt-3 text-sm text-amber-900 dark:text-amber-200">{{ $blocker['message'] }}</p>
        @endif

        <p class="mt-3 text-xs text-gray-600 dark:text-gray-400">
            {{ __('Requests are sent only to selected customers with permission.') }}
        </p>

        <div class="mt-4 flex flex-wrap items-center gap-2">
            @if ($primary !== null && $primary['action'] === 'add_customers')
                <x-filament::button type="button" size="sm" x-on:click="$dispatch('review-request-add-customer')">
                    {{ $primary['label'] }}
                </x-filament::button>
                @if ($importUrl !== null)
                    <x-filament::button tag="a" href="{{ $importUrl }}" size="sm" color="gray">
                        {{ __('Import CSV') }}
                    </x-filament::button>
                @endif
            @elseif ($primary !== null && $primary['action'] === 'sending_setup')
                <x-filament::button tag="a" href="{{ $sendingSetupUrl }}" size="sm">
                    {{ $primary['label'] }}
                </x-filament::button>
            @elseif ($primary !== null && $primary['action'] === 'review_link')
                <x-filament::button tag="a" href="{{ $reviewLinkFixUrl }}" size="sm">
                    {{ $primary['label'] }}
                </x-filament::button>
            @elseif ($primary !== null && $primary['action'] === 'edit_message')
                <x-filament::button type="button" size="sm" x-on:click="$wire.set('data.edit_message', true)">
                    {{ $primary['label'] }}
                </x-filament::button>
            @elseif ($primary !== null && $primary['action'] === 'review_and_send')
                <x-filament::button
                    type="button"
                    size="sm"
                    x-on:click="$wire.call('mountAction', '{{ $approved ? 'send' : 'approve' }}')"
                >
                    {{ $primary['label'] }}
                </x-filament::button>
            @endif

            @if ($isReady && $canSchedule && $approved)
                <x-filament::button type="button" size="sm" color="gray" x-on:click="$wire.call('mountAction', 'schedule')">
                    {{ __('Schedule for later') }}
                </x-filament::button>
            @endif
        </div>
    </div>
@endif
