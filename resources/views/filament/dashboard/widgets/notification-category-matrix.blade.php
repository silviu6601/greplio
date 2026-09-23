<x-filament::section
    :heading="__('Notifications')"
    :description="__('Choose what Greplio tells you about. Important approvals and customer problems reach you without a notification for every background event.')"
>
    <div class="space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <label class="text-sm font-medium text-gray-950 dark:text-white" for="notification-matrix-member">
                {{ __('Notifications for') }}
            </label>
            <select
                id="notification-matrix-member"
                class="fi-select-input text-sm"
                wire:change="selectMember($event.target.value)"
            >
                <option value="">{{ __('Workspace defaults') }}</option>
                @foreach ($this->members() as $id => $name)
                    <option value="{{ $id }}" @selected($userId === (int) $id)>{{ $name }}</option>
                @endforeach
            </select>
            @if ($userId !== null)
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('Your own preferences, with workspace defaults where you have not chosen.') }}</span>
            @endif
        </div>

        <div class="overflow-x-auto">
            <table class="w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                <thead>
                    <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <th class="py-2 pr-4 font-medium">{{ __('What it is about') }}</th>
                        @foreach ($this->channels() as $channel => $label)
                            <th class="px-3 py-2 text-center font-medium">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach ($this->matrix() as $category => $row)
                        <tr>
                            <td class="py-3 pr-4">
                                <p class="font-medium text-gray-950 dark:text-white">{{ $row['label'] }}</p>
                                <p class="text-xs text-gray-500 dark:text-gray-400">{{ $row['description'] }}</p>
                            </td>
                            @foreach ($this->channels() as $channel => $label)
                                @php $isOn = (bool) ($row['channels'][$channel] ?? false); @endphp
                                <td class="px-3 py-3 text-center">
                                    <button
                                        type="button"
                                        wire:click="toggle('{{ $category }}', '{{ $channel }}')"
                                        @disabled(! $this->canManage())
                                        class="inline-flex h-6 w-6 items-center justify-center rounded-full border text-xs {{ $isOn ? 'border-teal-600 bg-teal-600 text-white' : 'border-gray-300 bg-white text-transparent dark:border-white/20 dark:bg-white/5' }}"
                                        aria-label="{{ $row['label'].' — '.$label }}: {{ $isOn ? __('On') : __('Off') }}"
                                    >✓</button>
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <p class="text-xs text-gray-500 dark:text-gray-400">
            @if ($userId === null)
                {{ __('These are workspace defaults. Choose a team member to override them for that person only.') }}
            @else
                {{ __('Changes apply to this team member only.') }}
            @endif
        </p>
    </div>
</x-filament::section>
