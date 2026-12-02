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
                <form method="POST" action="{{ request()->fullUrl() }}" class="mt-6 space-y-4">
                    @csrf
                    <input type="hidden" name="request" value="{{ $request->uuid }}">
                    @if (filled(data_get($request->requested_information, 'details')))
                        <p class="text-sm leading-6 text-gray-700 dark:text-gray-300">{{ data_get($request->requested_information, 'details') }}</p>
                    @endif

                    @if ($inputType === 'profile_change_approval')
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

                    <div class="sticky bottom-0 -mx-5 border-t border-gray-200 bg-white px-5 py-3 dark:border-white/10 dark:bg-gray-900 sm:-mx-8 sm:px-8">
                        <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-primary-600 px-4 py-2 font-bold text-white hover:bg-primary-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600">
                            {{ __('Send this to Greplio') }}
                        </button>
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
