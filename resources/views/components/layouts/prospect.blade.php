<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="description" content="A free, evidence-backed public Google Business Profile review from Greplio.">
    <title>{{ isset($title) ? $title.' | Greplio' : 'Greplio Prospect Intelligence' }}</title>
    <link rel="shortcut icon" type="image/x-icon" href="{{ asset('images/favicon.ico') }}">
    @vite(['resources/css/app.css'])
    @stack('head')
    @livewireStyles
</head>
<body class="min-h-screen bg-slate-50 text-slate-950 antialiased">
    <header class="border-b border-slate-200/80 bg-white/90 backdrop-blur">
        <div class="mx-auto flex max-w-6xl items-center justify-between gap-4 px-4 py-4 sm:px-6">
            <a href="{{ route('prospect-analysis.index') }}" class="inline-flex items-center gap-3 rounded-lg focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-primary-700" aria-label="Greplio home">
                <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-primary-600 font-black text-white shadow-sm">G</span>
                <span>
                    <span class="block text-lg font-black tracking-tight">Greplio</span>
                    <span class="block text-[11px] font-semibold uppercase tracking-[0.18em] text-slate-500">Prospect Intelligence</span>
                </span>
            </a>
            <div class="flex items-center gap-3">
                @auth
                    <a href="{{ route('dashboard') }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100">Dashboard</a>
                @else
                    <a href="{{ route('login') }}" class="rounded-lg px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-100">Sign in</a>
                    <a href="{{ route('plan.start') }}" class="hidden rounded-lg bg-primary-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-primary-700 sm:inline-flex">Get started</a>
                @endauth
            </div>
        </div>
    </header>

    <main class="mx-auto w-full max-w-6xl px-4 py-8 sm:px-6 sm:py-12">{{ $slot }}</main>

    <footer class="border-t border-slate-200 bg-white">
        <div class="mx-auto flex max-w-6xl flex-col gap-2 px-4 py-6 text-xs text-slate-500 sm:flex-row sm:items-center sm:justify-between sm:px-6">
            <p>Greplio uses publicly observable information; selecting a listing does not verify ownership.</p>
            <p>No ranked outcome, revenue or customer growth is guaranteed.</p>
        </div>
    </footer>
    @livewireScripts
</body>
</html>
