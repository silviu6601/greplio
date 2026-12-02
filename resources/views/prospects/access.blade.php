<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <title>Greplio Prospect Intelligence access</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-slate-950 px-4 py-12 text-white antialiased">
    <main class="mx-auto w-full max-w-md">
        <div class="rounded-3xl border border-white/10 bg-white p-6 text-slate-950 shadow-2xl sm:p-8">
            <p class="text-sm font-bold uppercase tracking-[0.2em] text-primary-700">Greplio</p>
            <h1 class="mt-3 text-3xl font-bold tracking-tight">Controlled DEV access</h1>
            <p class="mt-3 text-sm leading-6 text-slate-600">Enter the temporary access code supplied to the acceptance reviewer. No Greplio account is required.</p>
            <form method="POST" action="{{ route('prospect-access.store', ['intended' => $intended]) }}" class="mt-6 space-y-4">
                @csrf
                <label for="prospect-access-code" class="block text-sm font-semibold">Access code</label>
                <input id="prospect-access-code" name="code" type="password" required autocomplete="one-time-code" class="min-h-12 w-full rounded-xl border border-slate-300 px-4 py-3 focus:border-primary-600 focus:outline-none focus:ring-2 focus:ring-primary-200">
                @error('code') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                <button type="submit" class="min-h-12 w-full rounded-xl bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-800">Continue securely</button>
            </form>
        </div>
    </main>
</body>
</html>
