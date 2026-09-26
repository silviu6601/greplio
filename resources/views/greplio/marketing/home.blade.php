{{--
    Step 44 — the Greplio public homepage.

    Simple, honest, product-specific: what Greplio monitors, what it prepares,
    what a human still approves, and how it keeps working between logins.
--}}
<x-layouts.app>
    <x-slot name="title">{{ __('Greplio — Your AI Google Reputation & Growth Manager') }}</x-slot>

    <section class="bg-primary-500 text-primary-50">
        <div class="mx-auto max-w-6xl px-4 py-20 md:py-28 text-center">
            <p class="inline-block rounded-full bg-white/10 px-3 py-1 text-sm">{{ __('Greplio · Your AI Google Reputation & Growth Manager') }}</p>
            <h1 class="mt-5 text-4xl md:text-6xl font-bold">{{ __('Grow and protect your business on Google.') }}</h1>
            <p class="mt-5 text-lg md:text-xl text-primary-100">
                {{ __('Greplio watches your Google reviews and profile across every location, prepares the work that needs doing, and keeps your team moving — even when nobody logs in.') }}
            </p>
            <div class="mt-8 flex flex-col sm:flex-row gap-3 justify-center">
                <x-button-link.primary elementType="a" href="{{ route('pricing') }}">{{ __('See the paid pilot — $1,000/month') }}</x-button-link.primary>
                <x-button-link.primary-outline elementType="a" href="{{ route('register') }}" class="bg-transparent text-primary-50 border-primary-50">{{ __('Create an account') }}</x-button-link.primary-outline>
            </div>
            <p class="mt-4 text-sm text-primary-200">{{ __('One workspace · up to 5 locations · concierge onboarding · cancel anytime') }}</p>
        </div>
    </section>

    <section id="features" class="mx-auto max-w-6xl px-4 py-16 md:py-20">
        <h2 class="text-3xl md:text-4xl font-bold text-center">{{ __('Everything a multi-location owner needs to stay on top of Google') }}</h2>
        <p class="mt-3 text-center text-gray-600 dark:text-gray-300">
            {{ __('Greplio prepares the work. You stay in control of anything that touches Google or your customers.') }}
        </p>

        <div class="mt-10 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ([
                ['Monitor reviews across locations', 'Every location is checked on a daily cadence; new reviews are imported and analysed automatically.'],
                ['AI-assisted reply preparation', 'Draft replies ready for a human to review, edit and approve. Greplio never publishes on its own.'],
                ['Detect recurring customer problems', 'Reviews are grouped into the real business problems behind them, so you fix causes instead of symptoms.'],
                ['Monitor Google profile health', 'Missing hours, phone, website, photos or categories are surfaced with a clear fix.'],
                ['Track local visibility', 'See how your locations appear in local search over time, without hourly noise.'],
                ['Prepare content', 'Content ideas and Google Post drafts are prepared for approval.'],
                ['Help teams generate more genuine reviews', 'Review requests, reminders and short team training — always honest, never incentivised.'],
                ['Executive reporting', 'A weekly brief and a monthly Executive Business Review for owners and HQ.'],
                ['Greplio keeps working between logins', 'Monitoring, analysis and safe preparation continue unattended, and it tells you what it handled.'],
            ] as [$title, $copy])
                <div class="rounded-xl border border-gray-200 dark:border-white/10 p-5">
                    <h3 class="font-semibold text-lg">{{ __($title) }}</h3>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __($copy) }}</p>
                </div>
            @endforeach
        </div>
    </section>

    <section class="bg-gray-50 dark:bg-white/5">
        <div class="mx-auto max-w-6xl px-4 py-14 grid gap-6 md:grid-cols-3">
            <div>
                <h3 class="font-semibold text-lg">{{ __('Monitored') }}</h3>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Greplio reads your public Google reviews and profile facts so you can see what customers see.') }}
                </p>
            </div>
            <div>
                <h3 class="font-semibold text-lg">{{ __('Prepared for you') }}</h3>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Replies, posts, profile fixes and customer-issue actions are prepared and waiting for your decision.') }}
                </p>
            </div>
            <div>
                <h3 class="font-semibold text-lg">{{ __('Published by you') }}</h3>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                    {{ __('Nothing is published to Google until you connect the location for publishing and approve the item.') }}
                </p>
            </div>
        </div>
    </section>

    <section id="faq" class="mx-auto max-w-4xl px-4 py-16">
        <h2 class="text-3xl font-bold text-center">{{ __('Common questions') }}</h2>
        <div class="mt-8 space-y-3">
            @foreach ([
                ['Do you publish replies automatically?', 'No. Greplio prepares drafts; a human reviews and approves them before anything is published.'],
                ['Do you write fake reviews or offer incentives?', 'Never. Greplio helps you ask real customers honestly and blocks incentive or gating language.'],
                ['What do I need to connect?', 'Your Google Business Profile locations. Monitoring starts from public Google data; publishing needs you to connect the location.'],
                ['How much does it cost?', 'The paid pilot is $1,000 per month for one workspace with up to five locations and concierge onboarding.'],
                ['Does it keep working when I do not log in?', 'Yes. Monitoring and safe preparation run on a daily cadence and every action is recorded in your activity log.'],
            ] as [$question, $answer])
                <details class="rounded-lg border border-gray-200 dark:border-white/10 p-4">
                    <summary class="font-medium cursor-pointer">{{ __($question) }}</summary>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ __($answer) }}</p>
                </details>
            @endforeach
        </div>
    </section>

    <section class="bg-primary-500 text-primary-50">
        <div class="mx-auto max-w-4xl px-4 py-14 text-center">
            <h2 class="text-3xl font-bold">{{ __('Start with the paid pilot') }}</h2>
            <p class="mt-3">{{ __('$1,000/month · one workspace · up to 5 locations · concierge onboarding') }}</p>
            <x-button-link.secondary elementType="a" href="{{ route('pricing') }}" class="mt-6">{{ __('See what is included') }}</x-button-link.secondary>
        </div>
    </section>
</x-layouts.app>
