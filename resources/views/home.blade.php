<x-layouts.app>
    <x-slot name="title">
        {{ __('Greplio — AI growth manager for Google Business Profile') }}
    </x-slot>

    <x-section.hero class="w-full mb-0 pb-16 pt-14 sm:pb-24 sm:pt-20">
        <div class="mx-auto max-w-4xl px-4 text-center">
            <x-pill class="bg-primary-50 text-primary-700">{{ __('AI growth manager for Google Business Profile') }}</x-pill>
            <x-heading.h1 class="mt-6 text-primary-50 font-bold">
                {{ __('Find out how to get more local customers from Google.') }}
            </x-heading.h1>
            <p class="mx-auto mt-5 max-w-2xl text-base leading-7 text-primary-50/90 sm:text-lg">
                {{ __('Greplio audits your Google Business Profile, finds where you are losing local visibility, and shows the most valuable next step — with real evidence, not guesses.') }}
            </p>

            <div class="mt-8 flex flex-col items-center justify-center gap-3 sm:flex-row">
                <a
                    href="{{ route('prospect-analysis.index') }}"
                    class="inline-flex min-h-12 w-full items-center justify-center rounded-xl bg-white px-6 py-3 text-base font-bold text-primary-700 shadow-lg transition hover:bg-primary-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white sm:w-auto"
                >
                    {{ __('Get my free business audit') }}
                </a>
                <a
                    href="{{ route('free-audit.connect') }}"
                    class="inline-flex min-h-12 w-full items-center justify-center rounded-xl border border-white bg-transparent px-6 py-3 text-base font-bold text-white transition hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white sm:w-auto"
                >
                    {{ __('Connect my Google Business Profile') }}
                </a>
            </div>

            <p class="mx-auto mt-6 max-w-xl text-sm text-primary-50/70">
                {{ __('Free, no credit card. Greplio reads public information and will not change your profile without your approval.') }}
            </p>
        </div>
    </x-section.hero>

    <div class="mx-auto max-w-6xl px-4 pb-20 sm:px-6">
        <div class="-mt-8 grid gap-4 sm:grid-cols-3">
            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="text-lg font-bold text-primary-900">{{ __('What the free audit discovers') }}</h2>
                <p class="mt-2 text-sm leading-6 text-slate-700">
                    {{ __('The real searches customers use, your Google Maps visibility at sampled local points, the competitors who show up instead of you, and profile or reputation issues worth fixing.') }}
                </p>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="text-lg font-bold text-primary-900">{{ __('What the AI Manager manages') }}</h2>
                <p class="mt-2 text-sm leading-6 text-slate-700">
                    {{ __('Greplio keeps watch on your profile and local visibility, prepares practical improvements, drafts posts and review replies for your approval, and tracks whether the work actually happened.') }}
                </p>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="text-lg font-bold text-primary-900">{{ __('Evidence, not promises') }}</h2>
                <p class="mt-2 text-sm leading-6 text-slate-700">
                    {{ __('Every recommendation points back to a measured observation. Greplio never guarantees rankings, reviews or growth, and never invents customer numbers.') }}
                </p>
            </section>
        </div>
    </div>
</x-layouts.app>
