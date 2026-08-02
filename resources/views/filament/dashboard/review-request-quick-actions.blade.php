@php
    $readiness = \App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource::readiness($record ?? null);
    $isReady = $readiness['is_ready'] ?? false;
    $error = $readiness['errors'][0] ?? __('Sending is not ready yet');
    $status = $record->status ?? null;
    $canSend = in_array($status, [\App\Constants\ReviewRequestCampaignStatus::DRAFT, \App\Constants\ReviewRequestCampaignStatus::READY, \App\Constants\ReviewRequestCampaignStatus::SCHEDULED, \App\Constants\ReviewRequestCampaignStatus::FAILED], true);
    $canSchedule = in_array($status, [\App\Constants\ReviewRequestCampaignStatus::DRAFT, \App\Constants\ReviewRequestCampaignStatus::READY, \App\Constants\ReviewRequestCampaignStatus::FAILED], true);
@endphp

<div class="flex flex-wrap items-center gap-2 rounded-lg border border-gray-200 bg-white px-4 py-3 shadow-sm dark:border-gray-800 dark:bg-gray-900">
    <span class="mr-2 text-xs font-medium uppercase text-gray-500 dark:text-gray-400">{{ __('Quick actions') }}</span>

    <button type="button" wire:click="save"
        class="inline-flex items-center gap-1.5 rounded-md bg-primary-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-primary-500 shadow-sm">
        <x-filament::icon icon="heroicon-o-check" class="h-4 w-4" />
        {{ __('Save') }}
    </button>

    <button type="button" x-on:click="$wire.call('mountAction', 'preview')"
        class="inline-flex items-center gap-1.5 rounded-md border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
        <x-filament::icon icon="heroicon-o-eye" class="h-4 w-4" />
        {{ __('Preview') }}
    </button>

    @if ($canSend)
        <button type="button" x-on:click="$wire.call('mountAction', 'send')"
            @if (! $isReady) disabled @endif
            @class([
                'inline-flex items-center gap-1.5 rounded-md border px-3 py-1.5 text-sm font-medium',
                'border-gray-300 text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800' => $isReady,
                'cursor-not-allowed border-gray-200 bg-gray-100 text-gray-400 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-500' => ! $isReady,
            ])
            @if (! $isReady) title="{{ $error }}" @endif>
            <x-filament::icon icon="heroicon-o-paper-airplane" class="h-4 w-4" />
            {{ __('Send Now') }}
        </button>
    @endif

    @if ($canSchedule)
        <button type="button" x-on:click="$wire.call('mountAction', 'schedule')"
            @if (! $isReady) disabled @endif
            @class([
                'inline-flex items-center gap-1.5 rounded-md border px-3 py-1.5 text-sm font-medium',
                'border-gray-300 text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800' => $isReady,
                'cursor-not-allowed border-gray-200 bg-gray-100 text-gray-400 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-500' => ! $isReady,
            ])
            @if (! $isReady) title="{{ $error }}" @endif>
            <x-filament::icon icon="heroicon-o-calendar-days" class="h-4 w-4" />
            {{ __('Schedule') }}
        </button>
    @endif
</div>
