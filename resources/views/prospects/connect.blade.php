<x-layouts.app>
    <x-slot name="title">Connect your Google Business Profile</x-slot>

    <div class="mx-auto max-w-3xl space-y-6">
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
            <p class="text-sm font-semibold uppercase tracking-[0.14em] text-slate-500">Your free audit is ready</p>
            <h1 class="mt-2 text-3xl font-bold tracking-tight text-slate-950 sm:text-4xl">Connect Google to claim your plan</h1>
            <p class="mt-3 text-base leading-7 text-slate-700">
                You reviewed
                @if ($businessName !== '')
                    <span class="font-semibold text-slate-950">{{ $businessName }}</span>
                @else
                    a business
                @endif
                @if ($address !== '')
                    <span class="text-slate-500">· {{ $address }}</span>
                @endif
                . Connect the exact Google Business Profile and Greplio will carry the audit into your dashboard. Greplio will not change your profile without your approval.
            </p>

 
            <p class="mt-4"><a href="{{ route('prospect-reports.mine', ['uuid' => $reportUuid]) }}" class="text-base font-semibold text-primary-700 underline">View your Business Growth Report</a></p>

            <form method="POST" action="{{ route('free-audit.google.connect') }}" class="mt-6">
                @csrf
                <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 text-base font-semibold text-white hover:bg-primary-700">
                    Connect Google Business Profile
                </button>
            </form>

            <p class="mt-4 text-sm text-slate-500">
                If the account you sign in to manages a different location, you will be able to choose the right one before the audit starts.
            </p>
        </section>
    </div>
</x-layouts.app>
