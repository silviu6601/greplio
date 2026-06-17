<x-filament-panels::page>
    <div class="space-y-6">
        <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('What Greplio does') }}</h2>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                {{ __('Greplio helps you monitor reviews, spot risks, create safe reply drafts, generate QR review assets, request honest feedback, track tasks, and report performance across locations. Once a location is connected, Greplio starts monitoring automatically.') }}
            </p>
            <div class="mt-4 flex flex-wrap gap-3">
                <a href="{{ \App\Filament\Dashboard\Pages\SetupGreplio::getUrl() }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                    {{ __('Open setup guide') }}
                </a>
                <a href="{{ \App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl('index') }}" class="inline-flex items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                    {{ __('Open locations') }}
                </a>
            </div>
        </section>

        <section class="grid gap-4 lg:grid-cols-2">
            @foreach ([
                __('First steps') => [
                    __('Use Command Center for today, Reviews for review work, Review Growth for QR assets and requests, Locations & Profiles for Google profile health, Actions for tasks and alerts, Reports for HQ summaries, and Settings for configuration.'),
                    __('Connect your Google Business Profile.'),
                    __('Greplio pulls recent reviews and profile data first.'),
                    __('Confirm location details.'),
                    __('Choose your industry.'),
                    __('Set brand voice.'),
                    __('Create QR review assets first if you want a simple growth tool.'),
                    __('Configure email/SMS review requests later if needed.'),
                    __('Invite your team when you are ready.'),
                ],
                __('Reviews and reply drafts') => [
                    __('The Reviews page is a simple hub for All Reviews, Needs Reply, Risk Alerts, AI Reply Drafts, and Reportable Reviews.'),
                    __('Reviews are imported from connected profiles.'),
                    __('Dashboard Google rating and total reviews come from the latest Business Profile sync.'),
                    __('Recent review rows show what Greplio imported recently and may be only a sample.'),
                    __('Ratings may show waiting for sync until profile data finishes importing.'),
                    __('AI replies are drafts. A person should review before publishing.'),
                    __('Risky reviews should be handled carefully.'),
                ],
                __('Review requests and QR assets') => [
                    __('The Review Growth page is a simple hub for QR Review Assets, Review Requests, Review Request Templates, Review Request Recipients, Sending Settings, and Performance.'),
                    __('QR assets are the easiest first growth tool.'),
                    __('Create location-specific QR signs and review links before asking staff to use them.'),
                    __('Templates help keep request wording safe and consistent.'),
                    __('Recipients should be imported only when you have permission to contact them, and opt-outs must be honored.'),
                    __('Email/SMS review requests are optional.'),
                    __('Review requests and QR assets do not change your rating directly; they help ask customers for honest feedback.'),
                    __('Ask for honest feedback. Do not ask only happy customers.'),
                    __('Do not offer incentives for reviews.'),
                    __('Performance appears only when real tracking data is available. Greplio does not show fake scans, clicks, or conversion rates.'),
                ],
                __('Google profile and SEO suggestions') => [
                    __('Suggestions are advisory.'),
                    __('Confirm accuracy before publishing.'),
                    __('Greplio does not post changes to Google automatically.'),
                    __('Active locations refresh daily by default. Monitoring settings are advanced and usually not needed.'),
                ],
                __('Staff tasks') => [
                    __('Tasks help locations remember what to do.'),
                    __('Managers can track completion.'),
                    __('Proof uploads can show work was completed.'),
                ],
                __('Reports and alerts') => [
                    __('HQ reports summarize ratings, reviews, risks, and tasks.'),
                    __('Alerts show what needs attention.'),
                ],
                __('Billing and location limits') => [
                    __('Plans are based on monitored locations.'),
                    __('Users do not increase the location limit.'),
                    __('Billing pages show orders, subscriptions, and payments.'),
                ],
                __('When a page is empty') => [
                    __('Empty pages usually mean data has not synced yet or setup is not complete.'),
                    __('Start with Setup Greplio and Locations.'),
                ],
            ] as $title => $items)
                <article class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ $title }}</h3>
                    <ul class="mt-3 space-y-2 text-sm text-gray-600 dark:text-gray-300">
                        @foreach ($items as $item)
                            <li class="flex gap-2">
                                <span class="mt-2 h-1.5 w-1.5 shrink-0 rounded-full bg-teal-600"></span>
                                <span>{{ $item }}</span>
                            </li>
                        @endforeach
                    </ul>
                </article>
            @endforeach
        </section>
    </div>
</x-filament-panels::page>
