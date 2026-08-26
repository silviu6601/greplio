<x-filament-panels::page>
    @php
        $health = $this->health();
        $setup = $this->providerSetup();
        $destinations = $this->destinations();
        $connection = $this->connection();
        $connected = $connection['connected'];
        $conflict = $connection['conflict'];
        $pending = collect($destinations)->firstWhere('id', $this->pendingDestinationId);
    @endphp

    <div class="mx-auto max-w-3xl space-y-6">
        @if ($conflict)
            <section class="rounded-lg border border-amber-300 bg-amber-50 p-6 shadow-sm dark:border-amber-700 dark:bg-amber-950/60">
                <div class="flex items-start gap-3">
                    <div class="min-w-0 flex-1 space-y-2">
                        <h2 class="text-base font-semibold text-amber-900 dark:text-amber-200">{{ __('Google connection') }}</h2>
                        <p class="text-sm font-medium text-amber-800 dark:text-amber-200">{{ __('Needs attention') }}</p>
                        <p class="text-sm text-amber-800 dark:text-amber-200">
                            {{ __('This Google Business Profile is also connected elsewhere and cannot be used for publishing until the connection is corrected.') }}
                        </p>
                    </div>
                    <button type="button" wire:click="refreshGoogle" class="inline-flex shrink-0 items-center rounded-md bg-amber-700 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-800">
                        {{ __('Review Google connection') }}
                    </button>
                </div>
            </section>
        @endif

        <section class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="flex items-start gap-3">
                <div class="min-w-0 flex-1 space-y-3">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('Connect Google Business') }}</h2>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                            {{ $conflict
                                ? __('This Business Profile is also connected elsewhere. Review the connection before continuing.')
                                : ($connected
                                ? __('This location is connected through Bundle.social. Greplio can use this connection for Google Business posts and approved review replies.')
                                : __('Connect the Google account that manages this exact Business Profile. Each location must be connected separately.')) }}
                        </p>
                    </div>

                    <ol class="list-decimal space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-300">
                        <li>{{ __('Choose this location’s Business Profile.') }}</li>
                        <li>{{ __('Connect through Bundle.social.') }}</li>
                        <li>{{ __('Return to Greplio and refresh connection.') }}</li>
                    </ol>

                    <dl class="grid gap-3 sm:grid-cols-2">
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Google Business') }}</dt>
                            <dd class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ $connected ? __('Connected through Bundle.social') : __('Setup required') }}</dd>
                        </div>
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Posting') }}</dt>
                            <dd class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ $health['posting_ready'] ? __('Ready') : __('Not ready') }}</dd>
                        </div>
                        <div class="rounded-md border border-gray-200 p-3 dark:border-gray-800">
                            <dt class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ __('Review replies') }}</dt>
                            <dd class="mt-1 text-sm font-medium text-gray-950 dark:text-white">{{ $health['review_reply_ready'] ? __('Ready') : __('Not ready') }}</dd>
                        </div>
                    </dl>

                    <div class="flex flex-wrap gap-3">
                        @if ($connected)
                            <button type="button" wire:click="refreshGoogle" class="inline-flex items-center rounded-md bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400">
                                {{ __('Manage Google Business connection') }}
                            </button>
                        @else
                            <button type="button" wire:click="connectGoogle" class="inline-flex items-center rounded-md bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400">
                                {{ __('Connect Google Business') }}
                            </button>
                            <button type="button" wire:click="refreshGoogle" class="inline-flex items-center rounded-md border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                                {{ __('Refresh connection') }}
                            </button>
                        @endif
                        <button type="button" wire:click="doLater" class="inline-flex items-center rounded-md border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                            {{ __('Do this later') }}
                        </button>
                    </div>

                    <p class="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950/60 dark:text-amber-200">
                        {{ __('Do not connect a different business profile. The connected Google Business Profile must match this Greplio location.') }}
                    </p>
                </div>
            </div>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
            <div class="max-w-2xl">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Review reply automation') }}</h2>
                @if ($reviewReplyMode === 'auto_safe_only')
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                        {{ __('Greplio can automatically publish suggested replies through Bundle.social for the selected star ratings. Use lower-star automatic replies carefully.') }}
                    </p>
                @elseif ($reviewReplyMode === 'approval_required')
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                        {{ __('Greplio creates approval requests before publishing replies.') }}
                    </p>
                @else
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">
                        {{ __('Replies are reviewed and published manually. Greplio does not post replies automatically in this mode.') }}
                    </p>
                @endif
                <div class="mt-4">
                    <label for="reviewReplyMode" class="block text-xs font-medium text-gray-500 dark:text-gray-400">
                        {{ __('Review reply mode') }}
                    </label>
                    <select
                        id="reviewReplyMode"
                        wire:model="reviewReplyMode"
                        class="mt-1 block w-full rounded-md border border-gray-200 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                    >
                        <option value="manual_only">{{ __('Manual only') }}</option>
                        <option value="auto_safe_only">{{ __('Automatic publish') }}</option>
                        <option value="approval_required">{{ __('Approval required') }}</option>
                    </select>
                </div>
            </div>
        </section>

        @if ($destinations !== [])
            <section class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-800 dark:bg-gray-900">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Choose the Business Profile for this Location') }}</h2>
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    @foreach ($destinations as $destination)
                        <article class="rounded-md border border-gray-200 p-4 dark:border-gray-800">
                            <div class="flex items-start justify-between gap-2">
                                <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ $destination['name'] }}</h3>
                                @if ($destination['bound_here'])
                                    <span class="shrink-0 rounded-full bg-teal-100 px-2 py-0.5 text-xs font-medium text-teal-800 dark:bg-teal-900 dark:text-teal-200">
                                        {{ __('Connected') }}
                                    </span>
                                @endif
                            </div>
                            @if ($destination['address'])
                                <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $destination['address'] }}</p>
                            @endif
                            @if ($destination['category'])
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $destination['category'] }}</p>
                            @endif
                            @if ($destination['bound_elsewhere_label'])
                                <p class="mt-2 text-xs font-medium text-amber-700 dark:text-amber-300">{{ $destination['bound_elsewhere_label'] }}</p>
                            @endif
                            <button
                                type="button"
                                wire:click="prepareDestination({{ $destination['id'] }})"
                                @disabled($destination['disabled'])
                                class="mt-3 inline-flex items-center rounded-md bg-gray-950 px-3 py-2 text-sm font-medium text-white hover:bg-gray-800 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200"
                            >
                                {{ $destination['bound_here'] ? __('Change Google profile') : __('Use this profile') }}
                            </button>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($pending !== null)
            <section class="rounded-lg border border-gray-300 bg-gray-50 p-6 shadow-sm dark:border-gray-700 dark:bg-gray-900">
                <h2 class="text-base font-semibold text-gray-950 dark:text-white">{{ __('Connect this Google Business Profile?') }}</h2>
                <dl class="mt-4 space-y-2 text-sm">
                    <div class="flex gap-2">
                        <dt class="w-40 shrink-0 text-gray-500 dark:text-gray-400">{{ __('Greplio location') }}</dt>
                        <dd class="font-medium text-gray-950 dark:text-white">{{ $this->locationName() }}</dd>
                    </div>
                    <div class="flex gap-2">
                        <dt class="w-40 shrink-0 text-gray-500 dark:text-gray-400">{{ __('Google Business Profile') }}</dt>
                        <dd class="font-medium text-gray-950 dark:text-white">{{ $pending['name'] }}</dd>
                    </div>
                    @if ($pending['address'])
                        <div class="flex gap-2">
                            <dt class="w-40 shrink-0 text-gray-500 dark:text-gray-400">{{ __('Address') }}</dt>
                            <dd class="text-gray-950 dark:text-white">{{ $pending['address'] }}</dd>
                        </div>
                    @endif
                </dl>
                <p class="mt-4 rounded-md bg-gray-100 px-3 py-2 text-sm text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                    {{ __('This Google profile will be used for Google posts and review replies for this location.') }}
                </p>
                <div class="mt-4 flex flex-wrap gap-3">
                    <button type="button" wire:click="confirmDestination" class="inline-flex items-center rounded-md bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400">
                        {{ __('Connect profile') }}
                    </button>
                    <button type="button" wire:click="cancelDestinationSelection" class="inline-flex items-center rounded-md border border-gray-200 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                        {{ __('Cancel') }}
                    </button>
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
