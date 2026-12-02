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
                <form method="POST" action="{{ request()->fullUrl() }}" class="mt-6 space-y-4">
                    @csrf
                    <input type="hidden" name="request" value="{{ $request->uuid }}">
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
                    <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-gray-950 px-4 py-2 font-bold text-white dark:bg-white dark:text-gray-950">
                        {{ __('Send this to Greplio') }}
                    </button>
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
