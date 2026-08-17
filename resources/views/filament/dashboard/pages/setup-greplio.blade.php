<x-filament-panels::page>
    @php
        $setup = $this->setupData();
    @endphp

    @if ($setup !== null)
        @php
            $progressPercent = max(0, min(100, (int) $setup['percent']));
            $dualProviderSetup = $this->dualProviderSetup();
        @endphp

        <div class="space-y-6">
            <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div class="max-w-3xl">
                        <p class="text-sm font-medium text-teal-700 dark:text-teal-300">{{ __('Welcome / Start Here') }}</p>
                        <h2 class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ __('Set up Greplio') }}</h2>
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                            {{ __('Greplio helps you monitor reviews, catch reputation risks, create safe reply drafts, generate QR review assets, suggest Google profile improvements, and turn follow-up into team tasks.') }}
                        </p>
                        @if ($setup['owner_setup'])
                            <p class="mt-2 text-sm font-medium text-gray-950 dark:text-white">
                                {{ __('Start with Add Location. Greplio uses Google profile data to confirm the location, import reviews, monitor risks, and build your dashboard automatically.') }}
                            </p>
                        @endif
                    </div>
                    <div class="w-full lg:max-w-xs">
                        <div class="flex items-center justify-between text-sm text-gray-600 dark:text-gray-300">
                            <span>{{ __('Setup progress') }}</span>
                            <span>{{ __(':completed of :total complete', ['completed' => $setup['completed'], 'total' => $setup['total']]) }} / {{ $progressPercent }}%</span>
                        </div>
                        <div class="mt-2 h-2 rounded-full bg-gray-100 dark:bg-gray-800" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $progressPercent }}" data-setup-progress="{{ $progressPercent }}">
                            <div class="h-2 rounded-full bg-teal-600 transition-all" style="width: {{ $progressPercent }}%; min-width: {{ $progressPercent > 0 && $progressPercent < 100 ? '0.5rem' : '0' }}"></div>
                        </div>
                    </div>
                </div>

                @if ($setup['next'] !== null && $setup['next']['action_url'] !== null)
                    <div class="mt-5 flex flex-wrap gap-3">
                        <a href="{{ $setup['next']['action_url'] }}" class="inline-flex items-center rounded-md bg-gray-950 px-4 py-2 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                            {{ $setup['next']['action_label'] }}
                        </a>
                        <a href="{{ \App\Filament\Dashboard\Pages\GreplioDocumentation::getUrl() }}" class="inline-flex items-center rounded-md border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                            {{ __('Learn how Greplio works') }}
                        </a>
                    </div>
                @endif
            </section>

            @if ($dualProviderSetup !== null)
                <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                    <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                        <div>
                            <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Google Business setup') }}</h2>
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                                {{ __('Connect Google to choose the Business Profile Greplio should manage. Reviews and profile data can still sync before this step is complete.') }}
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <a href="{{ $dualProviderSetup['social_accounts_url'] }}" class="inline-flex items-center rounded-md bg-teal-700 px-3 py-2 text-sm font-medium text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400">
                                {{ __('Connect Google Business') }}
                            </a>
                            <a href="{{ $dualProviderSetup['locations_url'] }}" class="inline-flex items-center rounded-md border border-gray-200 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                                {{ __('Manage Locations') }}
                            </a>
                        </div>
                    </div>

                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-gray-500 dark:text-gray-400">
                                    <th class="py-2 pr-4">{{ __('Business') }}</th>
                                    <th class="py-2 pr-4">{{ __('Reviews') }}</th>
                                    <th class="py-2 pr-4">{{ __('Google Connection') }}</th>
                                    <th class="py-2 pr-4">{{ __('Posting') }}</th>
                                    <th class="py-2 pr-4">{{ __('Replies') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($dualProviderSetup['rows'] as $row)
                                    <tr>
                                        <td class="py-2 pr-4">{{ $row['health']['location']->name }}</td>
                                        <td class="py-2 pr-4">{{ str($row['health']['read_state'])->headline() }}</td>
                                        <td class="py-2 pr-4">{{ str($row['health']['google_state'])->headline() }}</td>
                                        <td class="py-2 pr-4">{{ str($row['health']['posting_state'])->headline() }}</td>
                                        <td class="py-2 pr-4">{{ str($row['health']['replies_state'])->headline() }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>
            @endif

            @if ($setup['owner_setup'])
                <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                    <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('What you need first') }}</h2>
                    <div class="mt-4 grid gap-3 lg:grid-cols-3">
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Required') }}</p>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Add a location from Google. Confirm location details.') }}</p>
                        </div>
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Recommended') }}</p>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Choose business type. Set Brand Voice.') }}</p>
                        </div>
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Optional / safe to skip for now') }}</p>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('QR Review Assets, email/SMS review requests, team invites, SEO suggestions review, and growth plans.') }}</p>
                        </div>
                    </div>
                </section>
            @endif

            <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('How Greplio works') }}</h2>
                <ol class="mt-4 grid gap-3 lg:grid-cols-2">
                    @foreach ([
                        __('Add locations.'),
                        __('Greplio monitors Google reviews and Google profile data.'),
                        __('Official Google rating and total review count come from the latest Google profile data.'),
                        __('Synced reviews are used for recent activity, unanswered reviews, risks, and AI drafts.'),
                        __('Greplio monitors risky reviews, unanswered reviews, and review trends.'),
                        __('Greplio helps draft safe replies and creates follow-up tasks.'),
                        __('You can use QR review assets first, then configure email/SMS review requests later.'),
                        __('Greplio suggests profile and local SEO improvements, but does not post to Google automatically.'),
                        __('Greplio monitors active locations daily by default.'),
                        __('HQ tracks locations through dashboards, scorecards, alerts, and reports.'),
                    ] as $index => $step)
                        <li class="flex gap-3 rounded-md border border-gray-200 p-3 text-sm text-gray-700 dark:border-gray-800 dark:text-gray-300">
                            <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-teal-50 text-xs font-semibold text-teal-700 ring-1 ring-teal-600/20 dark:bg-teal-500/10 dark:text-teal-200 dark:ring-teal-400/20">{{ $index + 1 }}</span>
                            <span>{{ $step }}</span>
                        </li>
                    @endforeach
                </ol>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-4 text-sm shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Status legend') }}</h2>
                <div class="mt-3 flex flex-wrap gap-2 text-gray-600 dark:text-gray-300">
                    <span class="rounded-full bg-emerald-50 px-2 py-1 text-emerald-700 ring-1 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20">{{ __('Complete = ready') }}</span>
                    <span class="rounded-full bg-gray-50 px-2 py-1 text-gray-700 ring-1 ring-gray-500/20 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700">{{ __('Needs setup = action required') }}</span>
                    <span class="rounded-full bg-sky-50 px-2 py-1 text-sky-700 ring-1 ring-sky-600/20 dark:bg-sky-500/10 dark:text-sky-200 dark:ring-sky-400/20">{{ __('Waiting for Google profile data = data is being imported') }}</span>
                    <span class="rounded-full bg-amber-50 px-2 py-1 text-amber-700 ring-1 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-200 dark:ring-amber-400/20">{{ __('Not configured = settings missing') }}</span>
                    <span class="rounded-full bg-purple-50 px-2 py-1 text-purple-700 ring-1 ring-purple-600/20 dark:bg-purple-500/10 dark:text-purple-200 dark:ring-purple-400/20">{{ __('Safe to skip = optional for now') }}</span>
                </div>
            </section>

            <section class="rounded-lg border border-gray-200 bg-white p-5 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Where each area fits') }}</h2>
                <dl class="mt-4 grid gap-3 lg:grid-cols-2">
                    @foreach ([
                        __('Reputation Overview') => __('See ratings, risks, tasks, and performance across locations.'),
                        __('Review Management') => __('Monitor reviews, risks, reply drafts, and review sync health.'),
                        __('Locations') => __('Locations are the places Greplio monitors; Google profile data provides official rating, review totals, and monitoring status.'),
                        __('Growth Assets') => __('Create QR assets, review requests, SEO suggestions, and location growth plans.'),
                        __('Operations') => __('Track staff tasks, alerts, and notifications.'),
                        __('Settings') => __('Set Brand Voice, notification preferences, and advanced monitoring.'),
                    ] as $area => $subtitle)
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <dt class="text-sm font-medium text-gray-950 dark:text-white">{{ $area }}</dt>
                            <dd class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $subtitle }}</dd>
                        </div>
                    @endforeach
                </dl>
            </section>

            <section class="grid gap-4 lg:grid-cols-2">
                @foreach ($setup['items'] as $item)
                    <article class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-base font-semibold text-gray-950 dark:text-white">{{ $item['title'] }}</h3>
                                @if (($item['meta']['requirement_label'] ?? null) !== null)
                                    <p class="mt-1 text-xs font-medium uppercase tracking-wide text-teal-700 dark:text-teal-300">{{ $item['meta']['requirement_label'] }}</p>
                                @endif
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $item['description'] }}</p>
                            </div>
                            <span class="shrink-0 rounded-full px-2 py-1 text-xs font-medium ring-1 {{ $item['completed'] ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200 dark:ring-emerald-400/20' : 'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-gray-800 dark:text-gray-300 dark:ring-gray-700' }}">
                                {{ $item['status'] }}
                            </span>
                        </div>

                        @if (($item['meta']['plan_limit'] ?? null) !== null)
                            <p class="mt-3 rounded-md bg-sky-50 px-3 py-2 text-sm text-sky-900 ring-1 ring-sky-700/10 dark:bg-sky-500/10 dark:text-sky-100 dark:ring-sky-400/20">
                                {{ $item['meta']['plan_limit'] }}
                            </p>
                        @endif

                        <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">{{ $item['expectation'] }}</p>

                        <div class="mt-4 flex flex-wrap items-center gap-3">
                            @if ($item['action_url'] !== null && ! $item['completed'])
                                <a href="{{ $item['action_url'] }}" class="inline-flex items-center rounded-md bg-gray-950 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200">
                                    {{ $item['action_label'] }}
                                </a>
                            @endif
                            @if (($item['meta']['secondary_action_url'] ?? null) !== null && ! $item['completed'])
                                <details class="relative">
                                    <summary class="inline-flex cursor-pointer list-none items-center rounded-md border border-gray-200 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800" title="{{ __('More setup actions') }}">
                                        {{ __('More actions') }}
                                    </summary>
                                    <div class="absolute z-10 mt-2 w-44 rounded-md border border-gray-200 bg-white p-1 shadow-lg dark:border-gray-800 dark:bg-gray-900">
                                        <a href="{{ $item['meta']['secondary_action_url'] }}" class="block rounded px-3 py-2 text-sm text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-gray-800">
                                            {{ $item['meta']['secondary_action_label'] }}
                                        </a>
                                    </div>
                                </details>
                            @endif
                            @if ($item['skippable'] && ! $item['completed'])
                                <span class="text-sm text-gray-500 dark:text-gray-400">{{ __('Safe to skip for now') }}</span>
                            @endif
                        </div>
                    </article>
                @endforeach
            </section>
        </div>
    @endif
</x-filament-panels::page>
