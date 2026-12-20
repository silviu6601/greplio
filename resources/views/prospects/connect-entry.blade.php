<x-layouts.app>
    <x-slot name="title">Connect your Google Business Profile</x-slot>

    <div class="mx-auto max-w-3xl space-y-6">
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
            <p class="text-sm font-semibold uppercase tracking-[0.14em] text-slate-500">Direct connection</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight text-slate-950 sm:text-4xl">Connect your Google Business Profile</h1>
            <p class="mt-3 text-base leading-7 text-slate-700">
                Connect the Google account you use to manage your business. Greplio will read the authorized
                profile, run your free audit, and never change your profile without your approval.
            </p>

            <form method="POST" action="{{ route('free-audit.google.connect') }}" class="mt-6">
                @csrf
                <button type="submit" class="inline-flex min-h-12 items-center justify-center rounded-xl bg-primary-600 px-6 py-3 text-base font-bold text-white hover:bg-primary-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700">
                    Connect Google Business Profile
                </button>
            </form>

            <p class="mt-4 text-sm text-slate-500">
                If the account you sign in to manages a different location, you will be able to choose the right one before the audit starts.
            </p>
        </section>
    </div>
</x-layouts.app>
