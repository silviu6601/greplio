<x-filament-panels::page>
    @php($data = $this->portfolio())
    @php($proof = $data['proof'] ?? [])

    <div class="flex items-center justify-between rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Summaries refresh in the background; this page only reads persisted state.') }}</p>
        <button type="button" wire:click="mountAction('refreshCommandCenter')" class="rounded-lg bg-sky-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-sky-500">
            {{ __('Refresh client summaries') }}
        </button>
    </div>

    @if (($data['commercial'] ?? null) !== null)
        <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 text-xs text-gray-500 dark:border-white/10 dark:bg-white/5">
            {{ __('Agency plan') }}:
            @if (($data['commercial']['source'] ?? '') === 'agency_config_or_metadata')
                {{ __('Configured capacity — no separate agency billing plan yet') }}
            @else
                {{ str_replace('_', ' ', $data['commercial']['source']) }}
            @endif
            · {{ __('Clients') }}: {{ $data['commercial']['clients_used'] }} / {{ $data['commercial']['client_capacity'] }}
            @if (($data['commercial']['over_capacity_clients'] ?? false))
                · <span class="font-medium text-amber-700 dark:text-amber-300">{{ __('Over client capacity — new client linking is blocked; existing clients remain intact.') }}</span>
            @endif
        </div>
    @endif

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Clients managed') }}</p>
            <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $proof['clients_managed'] ?? 0 }}</p>
        </div>
        <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Locations managed') }}</p>
            <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $proof['locations_managed'] ?? 0 }}</p>
        </div>
        <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Actions prepared') }}</p>
            <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $proof['greplio_actions_prepared'] ?? 0 }}</p>
        </div>
        <div class="rounded-xl border border-gray-950/10 bg-white px-4 py-3 dark:border-white/10 dark:bg-white/5">
            <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('Clients needing attention') }}</p>
            <p class="text-lg font-semibold text-gray-950 dark:text-white">{{ $proof['clients_needing_attention'] ?? 0 }}</p>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Clients needing attention') }}</h2>
            <p class="mt-0.5 text-xs text-gray-400">{{ __('Deterministic priority — no client score. At most 10 clients shown.') }}</p>
        </div>
        <div class="divide-y divide-gray-950/5 dark:divide-white/5">
            @forelse ($data['priority_clients'] ?? [] as $client)
                @php($summary = $client['summary'] ?? [])
                <div class="px-4 py-3">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <a href="{{ $this->clientDeepLink((int) $client['tenant_id'], 'hq') }}" class="text-sm font-medium text-gray-900 hover:underline dark:text-white">
                            {{ $summary['client']['name'] ?? __('Client') }}
                        </a>
                        <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">{{ str_replace('_', ' ', (string) $client['priority']) }}</span>
                        <span class="text-xs text-gray-400">{{ $summary['state'] ?? '' }}</span>
                    </div>
                    <div class="mt-1 grid gap-1 text-xs text-gray-500 dark:text-gray-400 sm:grid-cols-2 lg:grid-cols-4">
                        <span>{{ __('Locations') }}: {{ $summary['locations'] ?? 0 }}</span>
                        <span>{{ __('Human exceptions') }}: {{ $summary['human_exceptions'] ?? 0 }}</span>
                        <span>{{ __('Reputation risks') }}: {{ $summary['reputation_risks'] ?? 0 }}</span>
                        <span>{{ __('Overdue operations') }}: {{ $summary['overdue_operations'] ?? 0 }}</span>
                    </div>
                    @if (($summary['canonical_nba']['title'] ?? null) !== null)
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('Next best action') }}: {{ $summary['canonical_nba']['title'] }}
                            @if (($summary['canonical_nba']['target_location_name'] ?? null) !== null)
                                · {{ $summary['canonical_nba']['target_location_name'] }}
                            @endif
                        </p>
                    @endif
                    @if (($summary['outcome_intelligence']['data_maturity'] ?? null) !== null)
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            {{ __('Outcome maturity') }}: {{ str_replace('_', ' ', $summary['outcome_intelligence']['data_maturity']) }}
                            · {{ __('Resolved/stable') }}: {{ (int) ($summary['outcome_intelligence']['issues_resolved_stable'] ?? 0) }}
                            · {{ __('Reopened') }}: {{ (int) ($summary['outcome_intelligence']['issues_reopened'] ?? 0) }}
                            · {{ __('No cross-client benchmark') }}
                        </p>
                    @endif
                    <div class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-400">
                        <a href="{{ $this->clientDeepLink((int) $client['tenant_id'], 'reviews') }}" class="hover:text-gray-600 dark:hover:text-gray-300">{{ __('Reviews') }}</a>
                        <a href="{{ $this->clientDeepLink((int) $client['tenant_id'], 'visibility') }}" class="hover:text-gray-600 dark:hover:text-gray-300">{{ __('Visibility') }}</a>
                        <a href="{{ $this->clientDeepLink((int) $client['tenant_id'], 'setup') }}" class="hover:text-gray-600 dark:hover:text-gray-300">{{ __('Setup') }}</a>
                        <a href="{{ $this->clientDeepLink((int) $client['tenant_id'], 'trust') }}" class="hover:text-gray-600 dark:hover:text-gray-300">{{ __('Trust activity') }}</a>
                    </div>
                </div>
            @empty
                <div class="px-4 py-3 text-sm text-gray-400">{{ __('No clients currently need attention.') }}</div>
            @endforelse
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('All managed clients') }}</h2>
        </div>
        <div class="divide-y divide-gray-950/5 dark:divide-white/5">
            @forelse ($data['clients'] ?? [] as $client)
                @php($summary = $client['summary'] ?? [])
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 text-sm">
                    <a href="{{ $this->clientDeepLink((int) $client['tenant_id'], 'hq') }}" class="font-medium text-gray-900 hover:underline dark:text-white">
                        {{ $summary['client']['name'] ?? __('Client') }}
                    </a>
                    <span class="text-xs text-gray-400">{{ $summary['locations'] ?? 0 }} {{ __('locations') }}</span>
                    <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ str_replace('_', ' ', (string) $client['priority']) }}</span>
                    <span class="ml-auto text-xs text-gray-400">
                        {{ __('Last cycle') }}: {{ $summary['last_successful_portfolio_cycle']['completed_at'] ?? '—' }}
                    </span>
                </div>
                @if (($summary['outcome_intelligence']['data_maturity'] ?? null) !== null)
                    <div class="px-4 pb-2.5 text-xs text-gray-400">
                        {{ __('Outcome maturity') }}: {{ str_replace('_', ' ', $summary['outcome_intelligence']['data_maturity']) }}
                        · {{ __('Resolved/stable') }}: {{ (int) ($summary['outcome_intelligence']['issues_resolved_stable'] ?? 0) }}
                        · {{ __('Reopened') }}: {{ (int) ($summary['outcome_intelligence']['issues_reopened'] ?? 0) }}
                        · {{ __('No cross-client benchmark') }}
                    </div>
                @endif
            @empty
                <div class="px-4 py-3 text-sm text-gray-400">{{ __('No clients linked yet. Add clients from the Clients page.') }}</div>
            @endforelse
        </div>
    </div>

    @if (($data['reports'] ?? []) !== [])
        <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
            <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Client reports') }}</h2>
            </div>
            <div class="divide-y divide-gray-950/5 dark:divide-white/5">
                @foreach ($data['reports'] as $report)
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 text-sm">
                        <span class="font-medium text-gray-900 dark:text-white">{{ $report['client'] }}</span>
                        <span class="text-xs text-gray-400">{{ __('Last report') }}: {{ $report['last_report']['generated_at'] ?? '—' }}</span>
                        <span class="ml-auto rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-300">{{ $report['status'] }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</x-filament-panels::page>
