<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Email preferences') }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-gray-50 text-gray-950 antialiased dark:bg-gray-950 dark:text-white">
    <main class="mx-auto flex min-h-screen w-full max-w-xl flex-col justify-center px-4 py-8">
        <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-900 sm:p-8">
            <h1 class="text-2xl font-bold">{{ __('Profile question emails') }}</h1>
            <p class="mt-3 text-gray-700 dark:text-gray-300">
                {{ __('These are transactional messages about actions that need your review. They are separate from marketing email.') }}
            </p>
            <p class="mt-3 text-sm font-medium">
                {{ __('Current status: :status', ['status' => $disabled ? __('Paused') : __('On')]) }}
            </p>

            @if ($saved)
                <p role="status" class="mt-4 rounded-lg bg-success-50 px-3 py-2 font-semibold text-success-800">
                    {{ __('Your preference has been saved.') }}
                </p>
            @endif

            <form method="POST" action="{{ request()->fullUrl() }}" class="mt-6">
                @csrf
                <input type="hidden" name="enabled" value="{{ $disabled ? 1 : 0 }}">
                <button type="submit" class="inline-flex min-h-11 w-full items-center justify-center rounded-lg bg-primary-600 px-4 py-2 font-bold text-white hover:bg-primary-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600">
                    {{ $disabled ? __('Turn emails back on') : __('Pause these emails') }}
                </button>
            </form>
        </div>
    </main>
</body>
</html>
