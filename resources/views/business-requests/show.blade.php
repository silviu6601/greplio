<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $request->reason }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-gray-50 text-gray-950 antialiased dark:bg-gray-950 dark:text-white">
    <main class="mx-auto flex min-h-screen w-full max-w-xl flex-col justify-center px-4 py-8">
        <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-900 sm:p-8">
            <p class="text-sm font-semibold text-gray-600 dark:text-gray-300">{{ $request->location?->name }}</p>
            <h1 class="mt-2 text-2xl font-bold">{{ $request->reason }}</h1>

            @if ($displayStatus === 'pending')
                @php
                    $inputType = data_get($request->requested_information, 'input_type', 'text');
                @endphp
                <form method="POST" action="{{ request()->fullUrl() }}" enctype="multipart/form-data" class="mt-6 space-y-4">
                    @csrf
                    <input type="hidden" name="request" value="{{ $request->uuid }}">
                    @if (filled(data_get($request->requested_information, 'details')))
                        <p class="text-sm leading-6 text-gray-700 dark:text-gray-300">{{ data_get($request->requested_information, 'details') }}</p>
                    @endif

                    @if ($inputType === 'adaptive_review')
                        @php
                            $reviewItems = collect(data_get($request->requested_information, 'items', []))
                                ->filter(fn ($item): bool => is_array($item) && filled($item['id'] ?? null));
                            $previousResponses = (array) data_get($request->response, 'items', []);
                        @endphp
                        @if ($progressSaved ?? false)
                            <div class="rounded-xl border border-success-200 bg-success-50 p-4 text-sm text-success-900 dark:border-success-500/30 dark:bg-success-500/10 dark:text-success-100" role="status">
                                {{ __('I saved your progress. You can close this page and continue with the same secure link before it expires.') }}
                            </div>
                        @endif
                        <p class="text-sm font-semibold text-gray-700 dark:text-gray-300">
                            {{ trans_choice('I prepared :count item for you to review. You can decide each one separately.', $reviewItems->count(), ['count' => $reviewItems->count()]) }}
                        </p>
                        @error('items')<p class="text-sm text-danger-600">{{ $message }}</p>@enderror
                        @error('authorization')<p class="text-sm text-danger-600">{{ $message }}</p>@enderror

                        <div class="space-y-4">
                            @foreach ($reviewItems as $item)
                                @php
                                    $itemId = (string) $item['id'];
                                    $inputId = 'review-item-'.$loop->index;
                                    $options = (array) ($item['options'] ?? []);
                                    $isProfileChange = ($item['kind'] ?? null) === 'profile_change';
                                    $isHours = ($item['field'] ?? null) === 'regular_hours';
                                    $decisionLabels = [
                                        'approve' => __('Approve this change'),
                                        'request_changes' => __('Request changes'),
                                        'yes' => __('Yes'),
                                        'no' => __('No'),
                                        'not_sure' => __('Not sure'),
                                        'confirm' => __('These are correct'),
                                        'correct' => __('I need to correct this'),
                                        'defer' => __('Save for later'),
                                    ];
                                @endphp
                                <fieldset class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-white/10 dark:bg-white/5">
                                    <legend class="px-1 text-base font-bold">{{ $item['title'] ?? __('Profile detail') }}</legend>
                                    <p class="mt-2 text-sm leading-6 text-gray-700 dark:text-gray-300">{{ $item['question'] ?? __('What would you like me to do?') }}</p>
                                    @if (filled($item['details'] ?? null))
                                        <p class="mt-2 text-sm leading-6 text-gray-600 dark:text-gray-300">{{ $item['details'] }}</p>
                                    @endif

                                    @if (filled($item['current_display'] ?? null) || filled($item['proposed_display'] ?? null))
                                        <dl class="mt-3 grid grid-cols-1 gap-3 text-sm sm:grid-cols-2">
                                            <div>
                                                <dt class="font-semibold">{{ __('Current') }}</dt>
                                                <dd class="mt-1 whitespace-pre-line break-words text-gray-700 dark:text-gray-300">{{ $item['current_display'] ?? __('Not currently set') }}</dd>
                                            </div>
                                            <div>
                                                <dt class="font-semibold">{{ __('Proposed') }}</dt>
                                                <dd class="mt-1 whitespace-pre-line break-words text-gray-950 dark:text-white">{{ $item['proposed_display'] ?? __('No automatic change') }}</dd>
                                            </div>
                                        </dl>
                                    @endif

                                    <div class="mt-4 grid grid-cols-1 gap-2" role="radiogroup" aria-labelledby="{{ $inputId }}-legend">
                                        <p id="{{ $inputId }}-legend" class="sr-only">{{ __('Choose one response for :item', ['item' => $item['title'] ?? __('this item')]) }}</p>
                                        @foreach ($options as $option)
                                            <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-gray-300 bg-white px-3 py-2 dark:border-white/15 dark:bg-gray-900">
                                                <input
                                                    id="{{ $inputId }}-{{ $loop->index }}"
                                                    type="radio"
                                                    name="items[{{ $itemId }}][decision]"
                                                    value="{{ $option }}"
                                                    class="size-4 accent-primary-600"
                                                    @checked(old('items.'.$itemId.'.decision', data_get($previousResponses, $itemId.'.decision')) === $option)
                                                >
                                                <span class="font-semibold">{{ $decisionLabels[$option] ?? \Illuminate\Support\Str::headline($option) }}</span>
                                            </label>
                                        @endforeach
                                    </div>

                                    @if ($isProfileChange)
                                        <div class="mt-3">
                                            <label for="{{ $inputId }}-comment" class="block text-sm font-semibold">{{ __('What should I change? (only needed when requesting changes)') }}</label>
                                            <textarea id="{{ $inputId }}-comment" name="items[{{ $itemId }}][comment]" rows="2" class="mt-1 block min-h-20 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">{{ old('items.'.$itemId.'.comment', data_get($previousResponses, $itemId.'.comment')) }}</textarea>
                                            @error('items.'.$itemId.'.comment')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                                        </div>
                                    @endif

                                    @if ($isHours)
                                        <div class="mt-3">
                                            <label for="{{ $inputId }}-correction" class="block text-sm font-semibold">{{ __('Correct hours (only needed if these are wrong)') }}</label>
                                            <textarea id="{{ $inputId }}-correction" name="items[{{ $itemId }}][correction]" rows="2" class="mt-1 block min-h-20 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">{{ old('items.'.$itemId.'.correction', data_get($previousResponses, $itemId.'.correction')) }}</textarea>
                                            @error('items.'.$itemId.'.correction')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                                        </div>
                                    @endif

                                    @php
                                        $valueType = (string) ($item['input_type'] ?? 'text');
                                    @endphp

                                    @if ($valueType === 'phone')
                                        <div class="mt-3">
                                            <label for="{{ $inputId }}-phone" class="block text-sm font-semibold">{{ __('What is the best public phone number for this location?') }}</label>
                                            <input id="{{ $inputId }}-phone" type="tel" name="items[{{ $itemId }}][phone]" value="{{ old('items.'.$itemId.'.phone', data_get($previousResponses, $itemId.'.phone')) }}" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950" autocomplete="tel">
                                        </div>
                                    @endif

                                    @if ($valueType === 'url')
                                        <div class="mt-3">
                                            <label for="{{ $inputId }}-url" class="block text-sm font-semibold">{{ __('What is the correct website for this location?') }}</label>
                                            <input id="{{ $inputId }}-url" type="url" name="items[{{ $itemId }}][url]" value="{{ old('items.'.$itemId.'.url', data_get($previousResponses, $itemId.'.url')) }}" class="mt-1 block min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950" autocomplete="url">
                                        </div>
                                    @endif

                                    @if ($valueType === 'hours')
                                        <div class="mt-3">
                                            <p class="text-sm font-semibold">{{ __('Select your regular opening hours') }}</p>
                                            @foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $day)
                                                <div class="mt-2 flex items-center gap-2">
                                                    <label class="flex min-h-11 flex-1 items-center gap-3 rounded-lg border border-gray-300 px-3 py-2 dark:border-white/15">
                                                        <input type="checkbox" name="items[{{ $itemId }}][hours][{{ strtolower($day) }}][open]" value="1" @checked(data_get($previousResponses, $itemId.'.hours.'.strtolower($day).'.open')) class="size-4 accent-primary-600">
                                                        <span class="font-semibold">{{ __($day) }}</span>
                                                    </label>
                                                    <input type="time" name="items[{{ $itemId }}][hours][{{ strtolower($day) }}][open_time]" value="{{ data_get($previousResponses, $itemId.'.hours.'.strtolower($day).'.open_time') }}" class="min-h-11 rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                                                    <span class="text-gray-500">–</span>
                                                    <input type="time" name="items[{{ $itemId }}][hours][{{ strtolower($day) }}][close_time]" value="{{ data_get($previousResponses, $itemId.'.hours.'.strtolower($day).'.close_time') }}" class="min-h-11 rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif

                                    @if ($valueType === 'media')
                                        <div class="mt-3">
                                            <label for="{{ $inputId }}-media" class="block text-sm font-semibold">{{ __('Upload a real photo you are authorized to use') }}</label>
                                            <input id="{{ $inputId }}-media" type="file" name="items[{{ $itemId }}][media]" accept="image/*" class="mt-1 block w-full text-sm text-gray-700 dark:text-gray-300">
                                        </div>
                                    @endif

                                    @if (in_array($valueType, ['enum', 'multi_enum'], true) && filled($item['allowed_values'] ?? null))
                                        <div class="mt-3">
                                            <p class="text-sm font-semibold">{{ $valueType === 'enum' ? __('Select one option') : __('Select all that apply') }}</p>
                                            @foreach ((array) $item['allowed_values'] as $allowedValue)
                                                <label class="mt-1 flex min-h-11 items-center gap-3 rounded-lg border border-gray-300 px-3 py-2 dark:border-white/15">
                                                    <input
                                                        type="{{ $valueType === 'enum' ? 'radio' : 'checkbox' }}"
                                                        name="items[{{ $itemId }}]{{ $valueType === 'enum' ? '[value]' : '[values][]' }}"
                                                        value="{{ $allowedValue }}"
                                                        class="size-4 accent-primary-600"
                                                        @if ($valueType === 'enum') @checked(old('items.'.$itemId.'.value', data_get($previousResponses, $itemId.'.value')) === (string) $allowedValue)
                                                        @else @checked(in_array((string) $allowedValue, (array) data_get($previousResponses, $itemId.'.values', []), true)) @endif
                                                    >
                                                    <span>{{ $allowedValue }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    @endif
                                </fieldset>
                            @endforeach
                        </div>
                    @elseif ($inputType === 'profile_change_approval')
                        <dl class="space-y-3 rounded-xl bg-gray-50 p-4 text-sm dark:bg-white/5">
                            <div>
                                <dt class="font-semibold">{{ __('Current') }}</dt>
                                <dd class="mt-1 whitespace-pre-line break-words text-gray-700 dark:text-gray-300">{{ data_get($request->requested_information, 'current_display') }}</dd>
                            </div>
                            <div>
                                <dt class="font-semibold">{{ __('Proposed') }}</dt>
                                <dd class="mt-1 whitespace-pre-line break-words text-gray-950 dark:text-white">{{ data_get($request->requested_information, 'proposed_display') }}</dd>
                            </div>
                        </dl>
                        <fieldset>
                            <legend class="text-sm font-semibold">{{ __('What would you like me to do?') }}</legend>
                            <div class="mt-2 space-y-2">
                                <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-gray-300 px-3 py-2 dark:border-white/15">
                                    <input type="radio" name="fields[decision]" value="approve" class="size-4 accent-primary-600" @checked(old('fields.decision') === 'approve')>
                                    <span class="font-semibold">{{ __('Approve this change') }}</span>
                                </label>
                                <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-gray-300 px-3 py-2 dark:border-white/15">
                                    <input type="radio" name="fields[decision]" value="request_changes" class="size-4 accent-primary-600" @checked(old('fields.decision') === 'request_changes')>
                                    <span class="font-semibold">{{ __('Request changes') }}</span>
                                </label>
                            </div>
                            @error('fields.decision')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                        </fieldset>
                        <div>
                            <label for="request-comment" class="block text-sm font-semibold">{{ __('What should I change? (optional unless requesting changes)') }}</label>
                            <textarea id="request-comment" name="fields[comment]" rows="3" class="mt-1 block min-h-24 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">{{ old('fields.comment') }}</textarea>
                            @error('fields.comment')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                        </div>
                    @elseif ($inputType === 'yes_no_not_sure')
                        @if (filled(data_get($request->requested_information, 'proposed_display')))
                            <div class="rounded-xl bg-gray-50 p-4 text-sm dark:bg-white/5">
                                <p class="font-semibold">{{ __('What I found or propose') }}</p>
                                <p class="mt-2 whitespace-pre-line text-gray-700 dark:text-gray-300">{{ data_get($request->requested_information, 'proposed_display') }}</p>
                            </div>
                        @endif
                        <fieldset>
                            <legend class="text-sm font-semibold">{{ data_get($request->requested_information, 'question', __('Please choose one')) }}</legend>
                            <div class="mt-2 grid grid-cols-1 gap-2">
                                @foreach (['yes' => __('Yes'), 'no' => __('No'), 'not_sure' => __('Not sure')] as $value => $label)
                                    <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-gray-300 px-3 py-2 dark:border-white/15">
                                        <input type="radio" name="fields[decision]" value="{{ $value }}" class="size-4 accent-primary-600" @checked(old('fields.decision') === $value)>
                                        <span class="font-semibold">{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            @error('fields.decision')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                        </fieldset>
                    @elseif ($inputType === 'hours_confirmation')
                        <div class="rounded-xl bg-gray-50 p-4 dark:bg-white/5">
                            <p class="text-sm font-semibold">{{ data_get($request->requested_information, 'question', __('Are these your regular opening hours?')) }}</p>
                            <p class="mt-2 whitespace-pre-line text-sm text-gray-700 dark:text-gray-300">{{ data_get($request->requested_information, 'current_display') }}</p>
                        </div>
                        <fieldset>
                            <legend class="text-sm font-semibold">{{ __('What should I do?') }}</legend>
                            <div class="mt-2 space-y-2">
                                <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-gray-300 px-3 py-2 dark:border-white/15">
                                    <input type="radio" name="fields[decision]" value="confirm" class="size-4 accent-primary-600" @checked(old('fields.decision') === 'confirm')>
                                    <span class="font-semibold">{{ __('These hours are correct') }}</span>
                                </label>
                                <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-gray-300 px-3 py-2 dark:border-white/15">
                                    <input type="radio" name="fields[decision]" value="correct" class="size-4 accent-primary-600" @checked(old('fields.decision') === 'correct')>
                                    <span class="font-semibold">{{ __('I need to correct them') }}</span>
                                </label>
                            </div>
                            @error('fields.decision')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                        </fieldset>
                        <div>
                            <label for="opening-hours-correction" class="block text-sm font-semibold">{{ __('Correct opening hours') }}</label>
                            <textarea id="opening-hours-correction" name="fields[opening_hours]" rows="3" class="mt-1 block min-h-24 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950">{{ old('fields.opening_hours') }}</textarea>
                            @error('fields.opening_hours')<p class="mt-1 text-sm text-danger-600">{{ $message }}</p>@enderror
                        </div>
                    @else
                        @foreach ((array) data_get($request->requested_information, 'fields', []) as $field)
                            @php
                                $label = match ($field) {
                                    'primary_category' => __('Main business category'),
                                    'services' => __('Main services customers should see'),
                                    'opening_hours' => __('Regular and holiday opening hours'),
                                    'business_description' => __('What your business does and who it helps'),
                                    'media' => __('A real business photo you are authorized to use'),
                                    default => \Illuminate\Support\Str::headline((string) $field),
                                };
                            @endphp
                            <div>
                                <label for="field-{{ $loop->index }}" class="block text-sm font-semibold">{{ $label }}</label>
                                <input
                                    id="field-{{ $loop->index }}"
                                    name="fields[{{ $field }}]"
                                    value="{{ old('fields.'.$field) }}"
                                    class="mt-1 block min-h-11 w-full rounded-lg border-gray-300 dark:border-gray-700 dark:bg-gray-950"
                                >
                                @error('fields.'.$field)
                                    <p class="mt-1 text-sm text-danger-600">{{ $message }}</p>
                                @enderror
                            </div>
                        @endforeach
                    @endif

                    <div class="sticky bottom-0 -mx-5 space-y-2 border-t border-gray-200 bg-white px-5 py-3 dark:border-white/10 dark:bg-gray-900 sm:-mx-8 sm:px-8">
                        <button type="submit" name="intent" value="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-primary-600 px-4 py-2 font-bold text-white hover:bg-primary-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600">
                            {{ $inputType === 'adaptive_review' ? __('Submit my decisions') : __('Send this to Greplio') }}
                        </button>
                        @if ($inputType === 'adaptive_review')
                            <button type="submit" name="intent" value="progress" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 font-semibold text-gray-900 hover:bg-gray-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 dark:border-white/15 dark:bg-gray-900 dark:text-white dark:hover:bg-white/5">
                                {{ __('Save and return later') }}
                            </button>
                        @endif
                    </div>
                </form>
            @else
                <p class="mt-4 text-gray-700 dark:text-gray-300">
                    {{ __('This request is :status.', ['status' => $displayStatus]) }}
                </p>
            @endif
        </div>
    </main>
</body>
</html>
