<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Thank you') }}</title>
    @vite(['resources/css/app.css'])
</head>
<body class="bg-gray-50 text-gray-950 antialiased dark:bg-gray-950 dark:text-white">
    <main class="mx-auto flex min-h-screen w-full max-w-xl flex-col justify-center px-4 py-8">
        <div class="rounded-xl bg-white p-5 shadow-sm dark:bg-gray-900 sm:p-8">
            <h1 class="text-2xl font-bold">{{ __("Thanks — I've saved your decisions.") }}</h1>
            <p class="mt-3 text-gray-700 dark:text-gray-300">{{ __("I'll use only the items you approved or confirmed. No Google change has been published yet, and I'll show you the exact status of any future approved change.") }}</p>
        </div>
    </main>
</body>
</html>
