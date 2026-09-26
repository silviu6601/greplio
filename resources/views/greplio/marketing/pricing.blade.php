{{--
    Step 44 — Greplio paid pilot pricing.

    The pilot is sold through the existing canonical Lemon Squeezy checkout; the
    price shown next to the checkout line is read from the plan catalogue so the
    page can never drift from what the checkout actually charges.
--}}
<x-layouts.app>
    <x-slot name="title">{{ __('Pricing — Greplio paid pilot') }}</x-slot>

    <section class="mx-auto max-w-4xl px-4 py-16 text-center">
        <p class="text-sm font-semibold uppercase tracking-wide text-primary-600">{{ __('Paid pilot') }}</p>
        <h1 class="mt-3 text-4xl md:text-5xl font-bold">{{ __('Greplio paid pilot') }}</h1>
        <p class="mt-4 text-lg text-gray-600 dark:text-gray-300">
            {{ __('One workspace, up to five Google locations, concierge onboarding — with our team alongside you for the first month.') }}
        </p>
    </section>

    <section class="mx-auto max-w-4xl px-4 pb-16">
        <div class="rounded-2xl border border-primary-200 dark:border-white/10 p-8">
            <div class="flex flex-col md:flex-row md:items-end md:justify-between gap-4">
                <div>
                    <h2 class="text-2xl font-bold">{{ __('Paid pilot') }}</h2>
                    <p class="mt-1 text-gray-600 dark:text-gray-300">{{ __('$1,000 / month') }}</p>
                </div>
                <x-button-link.primary elementType="a" href="{{ route('checkout.subscription', ['planSlug' => 'greplio-starter-monthly']) }}">{{ __('Start the pilot — secure checkout') }}</x-button-link.primary>
            </div>

            <ul class="mt-8 grid gap-3 sm:grid-cols-2 text-sm">
                @foreach ([
                    'One workspace',
                    'Up to 5 Google locations',
                    'Concierge onboarding',
                    'Daily review and profile monitoring',
                    'AI review analysis',
                    'Reply drafts prepared for your approval',
                    'Customer issue intelligence (recurring problems)',
                    'Google profile health, local SEO and local visibility insights',
                    'Review-growth tools (requests, reminders, team training)',
                    'Content preparation (content ideas and Google Post drafts)',
                    'Weekly summaries',
                    'Monthly Executive Business Review',
                ] as $item)
                    <li class="flex items-start gap-2">
                        <span aria-hidden="true" class="text-primary-600">✓</span>
                        <span>{{ __($item) }}</span>
                    </li>
                @endforeach
            </ul>

            <div class="mt-8 rounded-lg bg-gray-50 dark:bg-white/5 p-4 text-sm text-gray-700 dark:text-gray-200">
                <p class="font-medium">{{ __('How the pilot works') }}</p>
                <ul class="mt-2 space-y-1.5">
                    <li>{{ __('1. Check out through Lemon Squeezy — your workspace, subscription and invoice are created automatically.') }}</li>
                    <li>{{ __('2. We verify monitoring and set up your responsible person and notifications with you.') }}</li>
                    <li>{{ __('3. We review your first prepared replies, issues and the first Executive Business Review together.') }}</li>
                    <li>{{ __('4. Publishing to Google is switched on per location only after you authorize the connection.') }}</li>
                </ul>
            </div>

            <div class="mt-6 text-sm text-gray-600 dark:text-gray-300">
                <p>{{ __('Billed securely by Lemon Squeezy. Add up to five locations, cancel or change plan from your dashboard at any time.') }}</p>
                @if ($starterPrice !== null)
                    <p class="mt-2">{{ __('Checkout runs on the :plan plan (published price :price/month); Lemon Squeezy issues the invoice and receipt automatically.', ['plan' => 'Greplio Starter', 'price' => $starterPrice]) }}</p>
                @endif
                <p class="mt-2">{{ __('Greplio never publishes replies or posts without a human decision, never writes fake reviews and never offers incentives for reviews.') }}</p>
            </div>
        </div>

        <div class="mt-8 text-center text-sm text-gray-600 dark:text-gray-300">
            <p>{{ __('Questions before you start? Create an account and we will run the readiness check on your workspace with you.') }}</p>
            <a href="{{ route('login') }}" class="mt-2 inline-block font-medium text-primary-600 hover:underline dark:text-primary-400">{{ __('Already have an account? Log in') }}</a>
        </div>
    </section>
</x-layouts.app>
