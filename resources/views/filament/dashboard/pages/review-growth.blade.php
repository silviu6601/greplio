<x-filament-panels::page>
    @php
        $location = $this->selectedLocation();
        $destination = $this->destination();
    @endphp

    <div class="greplio-focused-flow">
        <header class="space-y-2">
            <p class="greplio-supporting">{{ $location->name }}</p>
            <h1 class="greplio-page-title">{{ __('Get More Reviews') }}</h1>
            <p class="greplio-body">{{ __("Genuine reviews come from a good experience and an easy way to leave one. I'll prepare neutral invitations and track scans separately from Google reviews.") }}</p>
        </header>

        @if ($destination === null)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300" role="status">
                {{ __('Greplio does not have a verified Google review destination for this location yet.') }}
            </div>
        @else
            <section class="space-y-3" aria-labelledby="review-destination">
                <h2 id="review-destination" class="greplio-section-title">{{ __('Official review destination') }}</h2>
                <a class="break-all text-sm text-primary-600 dark:text-primary-400" href="{{ $destination }}" target="_blank" rel="noopener">{{ $destination }}</a>
            </section>

            <section class="space-y-3" aria-labelledby="review-materials">
                <h2 id="review-materials" class="greplio-section-title">{{ __('Printable materials') }}</h2>
                <p class="greplio-supporting">{{ __('Every material uses the same neutral invitation: “Tell us about your experience.”') }}</p>
                @if ($this->canManage($location))
                    <div class="flex flex-wrap gap-2">
                        @foreach (\App\Services\ReviewManager\ReviewGrowthService::TYPES as $type => $label)
                            <x-filament::button wire:click="generateMaterial('{{ $type }}')" color="gray" icon="heroicon-o-qr-code" class="min-h-11">{{ __($label) }}</x-filament::button>
                        @endforeach
                    </div>
                @endif

                @if ($this->materials()->isEmpty())
                    <p class="text-sm text-gray-500">{{ __('No materials yet.') }}</p>
                @else
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($this->materials() as $material)
                            <li wire:key="material-{{ $material->id }}" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <div class="min-w-0">
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ $material->title }}</p>
                                    <p class="text-xs text-gray-500">{{ __('Scans') }}: {{ $this->scanCount($material) }} · {{ $material->created_at->isoFormat('LL') }}</p>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <a class="filament-button inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white" href="{{ $this->downloadUrl($material, 'pdf') }}" target="_blank" rel="noopener">{{ __('Download PDF') }}</a>
                                    <a class="filament-button inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 dark:border-white/10 dark:text-gray-300" href="{{ $this->downloadUrl($material, 'png') }}" target="_blank" rel="noopener">{{ __('Download QR') }}</a>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            <section class="space-y-3" aria-labelledby="review-reminders">
                <h2 id="review-reminders" class="greplio-section-title">{{ __('Staff reminders') }}</h2>
                @if ($this->canManage($location))
                    <form wire:submit="createReminder" class="flex flex-col gap-2 sm:flex-row">
                        <input type="text" wire:model="reminderTitle" placeholder="{{ __('Ask the next customer for a review') }}" class="min-h-11 w-full rounded-lg border-gray-300 text-base text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white sm:max-w-md">
                        <x-filament::button type="submit" icon="heroicon-o-bell" class="min-h-11">{{ __('Create reminder') }}</x-filament::button>
                    </form>
                @endif
                @if ($this->reminders()->isEmpty())
                    <p class="text-sm text-gray-500">{{ __('No reminders yet.') }}</p>
                @else
                    <ul class="divide-y divide-gray-200 border-y border-gray-200 dark:divide-white/10 dark:border-white/10">
                        @foreach ($this->reminders() as $reminder)
                            <li wire:key="reminder-{{ $reminder->id }}" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <div class="min-w-0">
                                    <p class="font-semibold text-gray-950 dark:text-white">{{ $reminder->title }}</p>
                                    <p class="text-xs text-gray-500">{{ str_replace('_', ' ', ucfirst($reminder->status)) }}@if ($reminder->snooze_until) · {{ __('until') }} {{ $reminder->snooze_until->isoFormat('LLL') }}@endif</p>
                                </div>
                                @if ($this->canManage($location))
                                    <div class="flex flex-wrap gap-2">
                                        @if ($reminder->status === 'pending')
                                            <x-filament::button wire:click="snoozeReminder({{ $reminder->id }})" color="gray" size="sm" class="min-h-11">{{ __('Snooze') }}</x-filament::button>
                                            <x-filament::button wire:click="completeReminder({{ $reminder->id }})" color="success" size="sm" class="min-h-11">{{ __('Complete') }}</x-filament::button>
                                        @elseif ($reminder->status === 'snoozed')
                                            <x-filament::button wire:click="completeReminder({{ $reminder->id }})" color="success" size="sm" class="min-h-11">{{ __('Complete') }}</x-filament::button>
                                        @endif
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
