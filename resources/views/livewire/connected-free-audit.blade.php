<div class="space-y-8">
    <x-section.hero class="w-full mb-8">
        <div class="mx-auto max-w-3xl px-4 py-10 text-center sm:py-16">
            <x-heading.h1 class="mt-4 text-primary-50 font-bold">Connect Google for your free audit.</x-heading.h1>
            <p class="mx-auto mt-4 max-w-xl text-lg text-primary-50/90">Free, no credit card, and I won't change your profile.</p>

            @if ($error)
                <p class="mx-auto mt-6 max-w-xl rounded-xl bg-red-100 px-4 py-3 text-sm font-semibold text-red-800" role="alert">{{ $error }}</p>
            @endif
        </div>
    </x-section.hero>

    @if ($status === 'expired')
        <section class="mx-auto max-w-3xl rounded-2xl border border-gray-200 bg-white p-6 text-center shadow-sm">
            <h2 class="greplio-section-title">Your Google connection has expired</h2>
            <p class="greplio-body mt-2">Connect Google again to continue. No changes were made to your profile.</p>
            <a href="{{ route('prospect-analysis.index') }}" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white">Connect Google again</a>
        </section>
    @endif

    @if ($status === 'selecting' && $channels !== [])
        <section class="mx-auto max-w-3xl rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6" aria-labelledby="location-heading">
            <h2 id="location-heading" class="greplio-section-title">Choose your business</h2>
            <p class="greplio-body mt-1">Select the Google Business Profile you want me to review. I'll only read the authorized data.</p>
            <div class="mt-4 space-y-3">
                @foreach ($channels as $channel)
                    <button type="button" wire:key="channel-{{ $channel['id'] }}" wire:click="selectChannel('{{ $channel['id'] }}')" wire:loading.attr="disabled" wire:target="selectChannel('{{ $channel['id'] }}')" @disabled($generating) class="w-full rounded-xl border border-gray-200 p-4 text-left transition hover:border-primary-500 hover:bg-primary-50/40 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-700 disabled:cursor-not-allowed disabled:opacity-60">
                        <span class="block font-bold text-gray-950">{{ $channel['name'] }}</span>
                        @if ($channel['address']) <span class="mt-1 block text-sm text-gray-700">{{ $channel['address'] }}</span> @endif
                        <span class="mt-3 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-bold text-white">{{ $generating ? 'Preparing...' : 'Run my free audit' }}</span>
                    </button>
                @endforeach
            </div>
        </section>
    @endif

    @if ($status === 'selected' && $selectedChannelId)
        @php($selectedChannel = collect($channels)->firstWhere('id', $selectedChannelId))
        <section class="mx-auto max-w-3xl rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
            <h2 class="greplio-section-title">{{ $selectedChannel['name'] ?? 'Your selected business' }}</h2>
            @if (filled($selectedChannel['address'] ?? null)) <p class="greplio-body mt-1">{{ $selectedChannel['address'] }}</p> @endif
            <button type="button" wire:click="selectChannel('{{ $selectedChannelId }}')" wire:loading.attr="disabled" @disabled($generating) class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60">Run my free audit</button>
        </section>
    @endif

    @if (in_array($status, ['submitting', 'queued', 'running'], true))
        @php($progress = $this->progress())
        <section class="mx-auto max-w-3xl rounded-2xl border border-gray-200 bg-white p-6 shadow-sm" wire:poll.2s="refreshReport" aria-live="polite">
            <h2 class="greplio-section-title">{{ $status === 'submitting' ? 'Preparing your audit' : 'Your audit is in progress' }}</h2>
            <p class="greplio-body mt-2">{{ $report?->business_name ?? 'Your selected business' }}</p>

            <div class="mt-5 space-y-2">
                @forelse ($progress['stages'] ?? [] as $stage)
                    @php($state = $stage['status'] ?? 'pending')
                    <div class="flex items-center gap-3 text-sm">
                        <span class="flex h-5 w-5 shrink-0 items-center justify-center">
                            @if ($state === 'completed')
                                <span class="text-emerald-600">✓</span>
                            @elseif ($state === 'active')
                                <span class="h-3 w-3 animate-pulse rounded-full bg-primary-600"></span>
                            @elseif ($state === 'skipped')
                                <span class="text-slate-400">—</span>
                            @else
                                <span class="h-3 w-3 rounded-full border border-slate-300"></span>
                            @endif
                        </span>
                        <span class="{{ $state === 'completed' ? 'text-gray-700' : ($state === 'active' ? 'font-semibold text-gray-950' : 'text-gray-500') }}">
                            {{ $stage['label'] }}
                            @if ($state === 'skipped') <span class="text-xs text-slate-400">(not available)</span> @endif
                        </span>
                    </div>
                @empty
                    <p class="text-sm text-gray-600">I've accepted your request and am preparing the audit.</p>
                @endforelse
            </div>
        </section>
    @endif

    @if ($status === 'no_locations')
        <section class="mx-auto max-w-3xl rounded-2xl border border-gray-200 bg-white p-6 text-center shadow-sm">
            <h2 class="greplio-section-title">No Google businesses found</h2>
            <p class="greplio-body mt-2">I connected to Google, but I couldn't find any businesses this account can manage. Try a different Google account or check again.</p>
            <a href="{{ route('prospect-analysis.index') }}" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white">Back to free audit</a>
        </section>
    @endif

    @if ($report && in_array($status, ['completed', 'completed_partial'], true))
        @php(app(\App\Services\Prospects\ProspectReportAccessService::class)->recordView($report, request(), 'connected_report_viewed'))
        <section class="mx-auto max-w-5xl" aria-label="Connected audit report">
            <x-prospects.report-content :report="$report" :token="null" :inline="false" />
            <div class="mt-6 flex flex-col gap-3 border-t border-gray-200 pt-5 sm:flex-row">
                <button type="button" wire:click="regenerate" wire:loading.attr="disabled" @disabled($generating) class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60">
                    {{ $generating ? 'Generating...' : 'Generate a new audit' }}
                </button>
                <a href="{{ route('free-audit.connected.pdf', ['connection' => $connectionUuid, 'report' => $reportId]) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 px-5 py-3 font-bold text-gray-900 hover:bg-gray-50">Download PDF</a>
                <a href="{{ route('free-audit.activate', ['connection' => $connectionUuid]) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700">Activate my AI Manager</a>
            </div>

            @if ($this->previousReports()->isNotEmpty())
                <section class="mt-8" aria-labelledby="previous-reports-heading">
                    <h2 id="previous-reports-heading" class="greplio-section-title">Previous audits</h2>
                    <ul class="mt-3 divide-y divide-gray-200 border-y border-gray-200">
                        @foreach ($this->previousReports() as $previous)
                            <li class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <p class="font-bold text-gray-950">{{ $previous->business_name }}</p>
                                    <p class="text-sm text-gray-600">{{ $previous->observed_at?->format('j F Y, H:i') }} · {{ str_replace('_', ' ', $previous->status) }}</p>
                                </div>
                                <a href="{{ route('free-audit.connected.pdf', ['connection' => $connectionUuid, 'report' => $previous->getKey()]) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-gray-300 px-4 py-2 text-sm font-bold text-gray-900 hover:bg-gray-50">Download PDF</a>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </section>
    @endif

    @if ($status === 'failed')
        <section class="mx-auto max-w-3xl rounded-2xl border border-red-200 bg-red-50 p-6 text-center">
            <h2 class="greplio-section-title">I couldn't complete this audit.</h2>
            <p class="mt-2 text-sm text-red-800" role="alert">{{ $report?->error_message ?: 'The provider data was unavailable.' }}</p>
            @if ($selectedChannelId)
                <button type="button" wire:click="regenerate" wire:loading.attr="disabled" @disabled($generating) class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-60">Try again</button>
            @endif
            <a href="{{ route('prospect-analysis.index') }}" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white">Back to free audit</a>
        </section>
    @endif

    @if ($status === 'revoked')
        <section class="mx-auto max-w-3xl rounded-2xl border border-gray-200 bg-white p-6 text-center shadow-sm">
            <h2 class="greplio-section-title">This audit is no longer available</h2>
            <p class="greplio-body mt-2">Please connect Google again to run a new audit.</p>
            <a href="{{ route('prospect-analysis.index') }}" class="mt-4 inline-flex min-h-11 items-center justify-center rounded-lg bg-primary-600 px-5 py-3 font-bold text-white">Connect Google</a>
        </section>
    @endif
</div>
