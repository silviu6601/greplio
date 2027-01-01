@php
    $canManage = $this->canManageLocation($location);
    $field = 'w-full min-h-11 rounded-lg border-gray-300 text-base text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white';
    $badge = ['ready_for_approval' => 'primary', 'needs_you' => 'warning', 'reconfirm' => 'warning', 'prepared' => 'primary', 'failed' => 'danger', 'verified' => 'success', 'observed' => 'success'];
@endphp
@php
    $questions = $this->questions();
    $waiting = $cards->where('state', 'ready_for_approval')->count();
@endphp
<p role="status" class="greplio-body font-semibold">
    {{ __(':approve waiting for your approval · :answer questions for you · :done verified on Google', ['approve' => $waiting, 'answer' => $questions->count(), 'done' => $cards->where('state', 'verified')->count()]) }}
</p>

@if ($canManage && $questions->isNotEmpty())
    <section class="greplio-card space-y-3" aria-labelledby="manager-questions">
        <h2 id="manager-questions" class="greplio-section-title">{{ __('What I need from you') }}</h2>
        <p class="greplio-supporting">{{ __('Short answers only. I remember them, and I never guess them.') }}</p>
        <div class="greplio-list">
        @foreach ($questions->take(\App\Services\ProfileOptimization\ProfileQuestionService::LIMIT) as $question)
            <div wire:key="question-{{ md5($question['key']) }}" class="space-y-2">
                <p class="greplio-item-title">{{ __($question['question']) }}</p>
                @if ($question['current'] !== [])
                    <p class="break-words text-sm text-gray-700 dark:text-gray-300">@foreach ($question['current'] as $line)<span class="block">{{ $line }}</span>@endforeach</p>
                @endif
                <div class="flex flex-col gap-2 sm:flex-row">
                    @foreach ($question['answers'] as $value => $label)
                        <x-filament::button wire:click="answer('{{ $question['key'] }}', '{{ $value }}')" wire:loading.attr="disabled" :color="$loop->first ? 'primary' : 'gray'" class="min-h-11">{{ __($label) }}</x-filament::button>
                    @endforeach
                </div>
            </div>
        @endforeach
        </div>
        @if ($questions->count() > \App\Services\ProfileOptimization\ProfileQuestionService::LIMIT)
            <p class="greplio-supporting">{{ __(':count more after these.', ['count' => $questions->count() - \App\Services\ProfileOptimization\ProfileQuestionService::LIMIT]) }}</p>
        @endif
        @error('proposal')<p role="alert" class="text-sm font-semibold text-danger-600">{{ $message }}</p>@enderror
    </section>
@endif

<section class="greplio-card space-y-3" aria-labelledby="manager-areas">
    <h2 id="manager-areas" class="greplio-section-title">{{ __('Your profile, area by area') }}</h2>
    <p class="greplio-supporting">{{ __('Anything ready for your decision comes first. Nothing changes on Google without your approval of the exact text.') }}</p>
    @if ($canManage)
        <x-filament::button wire:click="checkGoogle" wire:loading.attr="disabled" color="gray" icon="heroicon-o-arrow-path" class="min-h-11">{{ __('Check Google again') }}</x-filament::button>
    @endif

    <div class="greplio-list">
    @foreach ($cards as $card)
        <article wire:key="area-{{ $card['uid'] }}" class="space-y-3" aria-labelledby="area-{{ $card['uid'] }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 id="area-{{ $card['uid'] }}" class="greplio-item-title">{{ __($card['label']) }}</h3>
                <x-filament::badge color="{{ $badge[$card['state']] ?? 'gray' }}">{{ __($card['state_label']) }}</x-filament::badge>
            </div>
            <p class="text-sm text-gray-700 dark:text-gray-300">{{ __($card['discovered']) }} {{ __($card['why']) }}</p>

            @unless ($tabled ?? false)
            <dl class="grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                <div class="min-w-0">
                    <dt class="font-semibold text-gray-500 dark:text-gray-400">{{ __('Current') }}</dt>
                    <dd class="mt-1 break-words text-gray-700 dark:text-gray-300">
                        @forelse ($card['current'] as $line)<span class="block whitespace-pre-line">{{ $line }}</span>@empty{{ $card['key'] === 'products' ? __('I can’t read this from Google') : __('Not set') }}@endforelse
                    </dd>
                </div>
                @if ($card['proposed'] !== [])
                    <div class="min-w-0">
                        <dt class="font-semibold text-gray-500 dark:text-gray-400">{{ __('Proposed') }}</dt>
                        <dd class="mt-1 break-words text-gray-950 dark:text-white">
                            @foreach ($card['proposed'] as $line)<span class="block whitespace-pre-line">{{ $line }}</span>@endforeach
                        </dd>
                    </div>
                @endif
            </dl>
            @endunless

            @if ($card['removes'] !== [])
                <p class="break-words text-sm font-semibold text-danger-600">{{ __('No longer shown:') }} {{ implode(' · ', $card['removes']) }}</p>
            @endif

            @if ($card['confirmation'])<p class="text-sm font-semibold text-gray-800 dark:text-gray-200">{{ __($card['confirmation']) }}</p>@endif
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __($card['execution']) }}</p>
            @if ($card['verification'])<p class="text-sm text-gray-600 dark:text-gray-400">{{ $card['verification'] }}</p>@endif

            @if ($card['state'] === 'approved' && $card['proposed'] !== [])
                <details class="border-t border-gray-200 pt-3 dark:border-white/10">
                    <summary class="cursor-pointer font-semibold text-gray-950 dark:text-white">{{ __('Manual handoff steps') }}</summary>
                    <div class="mt-3 space-y-2 text-sm text-gray-700 dark:text-gray-300">
                        <p>{{ __('Open Google Business Profile for') }} <span class="font-semibold">{{ $location->name }}</span>.</p>
                        <p>{{ __('Keep every current service. Add or change only this prepared text:') }}</p>
                        <textarea readonly rows="4" class="w-full rounded-lg border border-gray-300 p-2 text-sm text-gray-950 dark:border-white/10 dark:bg-white/5 dark:text-white" aria-label="{{ __('Prepared change to copy') }}">{{ implode("\n", $card['proposed']) }}</textarea>
                        <p>{{ __('After you make the change in Google, press “Check Google again” above. Greplio will read the profile back and only mark it verified when Google shows the change. Your report is not provider-verified automatically.') }}</p>
                    </div>
                </details>
            @endif

            @if ($canManage && ($editing !== $card['key'] || $card['uid'] !== $card['key']))
                <div class="flex flex-col gap-2 sm:flex-row">
                    @if ($card['state'] === 'ready_for_approval')
                        <x-filament::button wire:click="approve({{ $card['action_id'] }}, '{{ $card['fingerprint'] }}')" wire:loading.attr="disabled" icon="heroicon-o-check-circle" class="min-h-11">{{ __('Approve this exact change') }}</x-filament::button>
                    @endif
                    @if ($card['can_edit'])
                        <x-filament::button wire:click="edit('{{ $card['key'] }}')" color="gray" icon="heroicon-o-pencil-square" class="min-h-11">{{ $card['proposed'] === [] ? __('Tell me what to change') : __('Edit') }}</x-filament::button>
                    @endif
                    @if (in_array($card['state'], ['ready_for_approval', 'approved'], true))
                        <x-filament::button wire:click="decline({{ $card['action_id'] }})" color="gray" icon="heroicon-o-x-mark" class="min-h-11">{{ __('Decline') }}</x-filament::button>
                    @endif
                    @if ($this->simulationAvailable() && $card['state'] === 'approved')
                        <x-filament::button wire:click="executeSimulated({{ $card['action_id'] }})" wire:loading.attr="disabled" color="info" icon="heroicon-o-beaker" class="min-h-11">{{ __('Run simulated execution') }}</x-filament::button>
                    @endif
                </div>
            @endif

            @if ($editing === $card['key'] && $card['can_edit'])
                <form wire:submit="saveProposal" x-init="$el.scrollIntoView({ block: 'center' })" class="space-y-3 border-t border-gray-200 pt-3 dark:border-white/10">
                    @switch($card['key'])
                        @case('description')
                            <label class="block text-sm font-semibold">{{ __('Your description (up to 750 characters)') }}
                                <textarea wire:model="input.text" rows="7" maxlength="750" class="{{ $field }} mt-1"></textarea>
                            </label>
                            <x-filament::button type="button" wire:click="draftDescription" wire:loading.attr="disabled" color="gray" icon="heroicon-o-sparkles" class="min-h-11 w-full sm:w-auto">{{ __('Draft it for me') }}</x-filament::button>
                            <p class="text-sm text-gray-600 dark:text-gray-400" wire:loading wire:target="draftDescription">{{ __('I am writing a draft from your profile facts…') }}</p>
                            @break
                        @case('primary_category')
                        @case('additional_categories')
                            @php $categoryResults = $this->categoryResults(); @endphp
                            @if ($this->categoryChoices !== [])
                                <div class="flex flex-wrap gap-2">
                                    @foreach ($this->categoryChoices as $name => $displayName)
                                        <span class="inline-flex min-h-11 items-center gap-2 px-1 py-2 text-sm font-semibold text-gray-950 dark:text-white">
                                            {{ $displayName }}
                                            <button type="button" wire:click="removeCategory('{{ $name }}')" class="text-gray-500 hover:text-gray-700 dark:hover:text-gray-300" aria-label="{{ __('Remove :category', ['category' => $displayName]) }}">×</button>
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                            <label class="block text-sm font-semibold">{{ __('Search Google categories') }}
                                <input type="search" wire:model.live="categorySearch" placeholder="{{ __('Type to search…') }}" class="{{ $field }} mt-1">
                            </label>
                            @if ($categoryResults !== [])
                                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                                    @foreach ($categoryResults as $result)
                                        <li class="py-1">
                                            <button type="button" wire:click="selectCategory('{{ $result['name'] }}', '{{ $result['displayName'] }}')" class="w-full text-left text-sm text-gray-700 hover:text-gray-950 dark:text-gray-300 dark:hover:text-white">{{ $result['displayName'] }}</button>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            @break
                        @case('services')
                        @case('products')
                        @case('service_area')
                            <label class="block text-sm font-semibold">{{ match ($card['key']) {
                                'services' => __('Your services, one per line, optionally “Name - short description”. Add, reword or delete lines.'),
                                'products' => __('The products you sell, one per line'),
                                'service_area' => __('The towns or areas you serve, one per line'),
                            } }}
                                <textarea wire:model="input.text" rows="5" class="{{ $field }} mt-1"></textarea>
                            </label>
                            @break
                        @case('attributes')
                        @case('accessibility')
                            <label class="block text-sm font-semibold">{{ __('Question') }}
                                <select wire:model="input.attribute" class="{{ $field }} mt-1">
                                    <option value="">{{ __('Choose one') }}</option>
                                    @foreach ($this->attributeOptions($card['key']) as $name => $label)<option value="{{ $name }}">{{ $label }}</option>@endforeach
                                </select>
                            </label>
                            <label class="block text-sm font-semibold">{{ __('Is this true for your business?') }}
                                <select wire:model="input.answer" class="{{ $field }} mt-1">
                                    <option value="">{{ __('Choose') }}</option><option value="yes">{{ __('Yes') }}</option><option value="no">{{ __('No') }}</option>
                                </select>
                            </label>
                            @break
                        @case('regular_hours')
                            <p class="text-sm">{{ __('Leave a day empty if you are closed. A closing time earlier than opening means after midnight.') }}</p>
                            @foreach (['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'] as $day)
                                <fieldset class="grid grid-cols-2 gap-2">
                                    <legend class="text-sm font-semibold">{{ __(ucfirst(strtolower($day))) }}</legend>
                                    <input type="time" wire:model="input.hours.{{ $day }}.open" aria-label="{{ ucfirst(strtolower($day)) }} opens" class="{{ $field }}">
                                    <input type="time" wire:model="input.hours.{{ $day }}.close" aria-label="{{ ucfirst(strtolower($day)) }} closes" class="{{ $field }}">
                                </fieldset>
                            @endforeach
                            @break
                        @case('special_hours')
                            <label class="block text-sm font-semibold">{{ __('Date') }}<input type="date" wire:model="input.date" class="{{ $field }} mt-1"></label>
                            <label class="flex min-h-11 items-center gap-2 text-sm font-semibold"><input type="checkbox" wire:model="input.closed" class="rounded">{{ __('Closed all day') }}</label>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="block text-sm">{{ __('Opens') }}<input type="time" wire:model="input.open" class="{{ $field }} mt-1"></label>
                                <label class="block text-sm">{{ __('Closes') }}<input type="time" wire:model="input.close" class="{{ $field }} mt-1"></label>
                            </div>
                            @break
                        @case('address')
                            <label class="block text-sm font-semibold">{{ __('Street address') }}<textarea wire:model="input.text" rows="2" class="{{ $field }} mt-1"></textarea></label>
                            <label class="block text-sm font-semibold">{{ __('City') }}<input type="text" wire:model="input.locality" class="{{ $field }} mt-1"></label>
                            <label class="block text-sm font-semibold">{{ __('State or county') }}<input type="text" wire:model="input.administrative_area" class="{{ $field }} mt-1"></label>
                            <label class="block text-sm font-semibold">{{ __('ZIP or postal code') }}<input type="text" wire:model="input.postal_code" class="{{ $field }} mt-1"></label>
                            @break
                        @case('links')
                            <label class="block text-sm font-semibold">{{ __('What the link is for') }}
                                <select wire:model="input.type" class="{{ $field }} mt-1">
                                    <option value="">{{ __('Choose one') }}</option>
                                    @foreach (\App\Services\ProfileOptimization\ProfileValueFormatter::LINK_TYPES as $type => $label)<option value="{{ $type }}">{{ __($label) }}</option>@endforeach
                                </select>
                            </label>
                            <label class="block text-sm font-semibold">{{ __('Web address') }}<input type="url" wire:model="input.text" class="{{ $field }} mt-1"></label>
                            @break
                        @case('photos')
                            <label class="block text-sm font-semibold">{{ __('A real photo of your business (JPG or PNG)') }}<input type="file" wire:model="photo" accept="image/jpeg,image/png" class="mt-1 block min-h-11 w-full text-sm"></label>
                            <label class="block text-sm font-semibold">{{ __('What it shows') }}
                                <select wire:model="input.category" class="{{ $field }} mt-1">
                                    <option value="">{{ __('Choose one') }}</option>
                                    @foreach (['EXTERIOR' => 'Outside', 'INTERIOR' => 'Inside', 'PRODUCT' => 'A product', 'AT_WORK' => 'The team at work', 'FOOD_AND_DRINK' => 'Food and drink', 'MENU' => 'The menu', 'TEAMS' => 'The team', 'ADDITIONAL' => 'Something else'] as $value => $label)<option value="{{ $value }}">{{ __($label) }}</option>@endforeach
                                </select>
                            </label>
                            <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" wire:model="input.authentic" class="rounded">{{ __('This is a real photo of my business and I may use it.') }}</label>
                            @break
                        @default
                            <label class="block text-sm font-semibold">{{ __($card['label']) }}<input type="text" wire:model="input.text" class="{{ $field }} mt-1"></label>
                    @endswitch
                    @error('proposal')<p role="alert" class="text-sm font-semibold text-danger-600">{{ $message }}</p>@enderror
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <x-filament::button type="submit" icon="heroicon-o-eye" class="min-h-11" wire:loading.attr="disabled">{{ in_array($card['key'], ['products', 'service_area'], true) ? __('Save my list') : __('Show me the change') }}</x-filament::button>
                        <x-filament::button type="button" wire:click="cancelEdit" color="gray" class="min-h-11">{{ __('Cancel') }}</x-filament::button>
                    </div>
                </form>
            @endif
        </article>
    @endforeach
    </div>
</section>
