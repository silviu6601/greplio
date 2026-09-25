<x-filament-panels::page>
    <div class="space-y-4">
        <x-filament::section data-greplio-review-reminders>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:border-white/10 dark:text-gray-400">
                            <th class="py-2 pr-3">{{ __('Location') }}</th>
                            <th class="px-3 py-2">{{ __('Reminder') }}</th>
                            <th class="px-3 py-2">{{ __('Recipient') }}</th>
                            <th class="px-3 py-2">{{ __('Schedule') }}</th>
                            <th class="px-3 py-2">{{ __('Channels') }}</th>
                            <th class="px-3 py-2">{{ __('Status') }}</th>
                            <th class="py-2 pl-3 text-right">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($this->rows() as $row)
                            <tr class="border-b border-gray-100 last:border-0 dark:border-white/5" data-greplio-reminder-row="{{ $row['location']->id }}">
                                <td class="py-2.5 pr-3 font-medium text-gray-950 dark:text-white">{{ $row['location']->name }}</td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">{{ __('Ask for reviews') }}</td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">{{ $row['recipients'] === [] ? __('Not set') : implode(', ', $row['recipients']) }}</td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">{{ $row['schedule'] }}</td>
                                <td class="px-3 py-2.5 text-gray-700 dark:text-gray-300">{{ $row['channels'] }}</td>
                                <td class="px-3 py-2.5">
                                    <span @class([
                                        'rounded-full px-2 py-0.5 text-xs font-medium ring-1',
                                        'bg-emerald-50 text-emerald-700 ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-300' => $row['state'] === 'ACTIVE',
                                        'bg-amber-50 text-amber-700 ring-amber-200 dark:bg-amber-500/10 dark:text-amber-300' => $row['state'] === 'NEEDS_RECIPIENT',
                                        'bg-gray-50 text-gray-600 ring-gray-200 dark:bg-white/5 dark:text-gray-300' => in_array($row['state'], ['PAUSED', 'NOT_CONFIGURED'], true),
                                    ])>{{ $row['status'] }}</span>
                                </td>
                                <td class="py-2.5 pl-3 text-right">
                                    <div class="flex justify-end gap-2">
                                        <x-filament::button size="sm" color="gray" wire:click="edit({{ $row['location']->id }})">{{ $row['action_label'] }}</x-filament::button>
                                        <x-filament::button size="sm" color="gray" data-greplio-ack="{{ $row['location']->id }}" wire:click="acknowledgeToday({{ $row['location']->id }})">{{ __('Done for today') }}</x-filament::button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>

        @if ($editingLocationId !== null)
            <x-filament::section :heading="__('Reminder settings')" data-greplio-reminder-form>
                <div class="grid gap-4 md:grid-cols-2">
                    <label class="text-sm">
                        <span class="mb-1 block text-gray-600 dark:text-gray-300">{{ __('Recipients') }}</span>
                        <select multiple wire:model="recipientUserIds" class="fi-select-input w-full rounded-lg border-gray-300 text-sm dark:border-white/10">
                            @foreach ($this->memberOptions() as $id => $name)
                                <option value="{{ $id }}">{{ $name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-sm">
                        <span class="mb-1 block text-gray-600 dark:text-gray-300">{{ __('Reminder time (location local time)') }}</span>
                        <input type="time" wire:model="remindAt" class="fi-input w-full rounded-lg border-gray-300 text-sm dark:border-white/10" />
                    </label>
                    <div class="text-sm">
                        <span class="mb-1 block text-gray-600 dark:text-gray-300">{{ __('Weekdays') }}</span>
                        <div class="flex flex-wrap gap-2">
                            @foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'] as $day => $label)
                                <label class="inline-flex items-center gap-1 rounded-full border border-gray-200 px-2 py-1 text-xs dark:border-white/10">
                                    <input type="checkbox" value="{{ $day }}" wire:model="weekdays" /> {{ $label }}
                                </label>
                            @endforeach
                        </div>
                    </div>
                    <div class="space-y-2 text-sm">
                        <label class="flex items-center gap-2">
                            <input type="checkbox" wire:model="useWorkingHours" /> {{ __('Use team working hours') }}
                        </label>
                        <label class="flex items-center gap-2">
                            <input type="checkbox" wire:model="enabled" /> {{ __('Reminder active') }}
                        </label>
                    </div>
                </div>
                <div class="mt-4 flex gap-2">
                    <x-filament::button size="sm" wire:click="save">{{ __('Save reminder') }}</x-filament::button>
                </div>
                @php($preview = $this->coachingPreview())
                @if ($preview !== null)
                    <div class="mt-4 rounded-lg border border-gray-200 bg-gray-50/60 p-3 dark:border-white/10 dark:bg-white/5" data-greplio-coaching-preview>
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('Your team will receive') }}</p>
                        <p class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ __('Review reminder · :location', ['location' => $this->locationName($editingLocationId)]) }}</p>
                        <p class="mt-1 text-sm text-gray-700 dark:text-gray-200">{{ $preview['moment'] }}</p>
                        <p class="mt-1 text-sm text-gray-700 dark:text-gray-200">{{ __('Suggested phrase: :script', ['script' => '"'.$preview['script'].'"']) }}</p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Remember: :rule', ['rule' => $preview['rule']]) }}</p>
                        <p class="mt-1 text-[11px] text-gray-400 dark:text-gray-500">{{ $preview['source'] === 'AI' ? __('Location training') : __('Standard safe guidance') }}</p>
                    </div>
                @endif
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Internal reminder only — this never sends a review request to a customer. Ask consistently, with no incentives and no rating requests.') }}</p>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
