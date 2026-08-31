@php
    $briefing = $this->briefing();
    $status = $briefing['status'] ?? null;
    $statusLabel = match ($status) {
        \App\Services\Greplio\GreplioManagerBriefService::STATUS_HEALTHY => __('Healthy'),
        \App\Services\Greplio\GreplioManagerBriefService::STATUS_NEEDS_ATTENTION => __('Needs attention'),
        \App\Services\Greplio\GreplioManagerBriefService::STATUS_ACTION_REQUIRED => __('Action required'),
        default => __('Getting started'),
    };
    $statusTone = match ($status) {
        \App\Services\Greplio\GreplioManagerBriefService::STATUS_HEALTHY => 'bg-emerald-50 text-emerald-700 ring-emerald-200 dark:bg-emerald-500/10 dark:text-emerald-400 dark:ring-emerald-500/30',
        \App\Services\Greplio\GreplioManagerBriefService::STATUS_NEEDS_ATTENTION => 'bg-orange-50 text-orange-700 ring-orange-200 dark:bg-orange-500/10 dark:text-orange-400 dark:ring-orange-500/30',
        \App\Services\Greplio\GreplioManagerBriefService::STATUS_ACTION_REQUIRED => 'bg-red-50 text-red-700 ring-red-200 dark:bg-red-500/10 dark:text-red-400 dark:ring-red-500/30',
        default => 'bg-gray-50 text-gray-700 ring-gray-200 dark:bg-gray-500/10 dark:text-gray-300 dark:ring-gray-500/30',
    };
@endphp

<x-filament-widgets::widget>
    <x-filament::section data-greplio-manager>
        <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold text-gray-950 dark:text-white">
                    {{ __('Greplio Manager') }}
                </h2>
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    {{ __('AI Google Reputation & Growth Manager') }}
                </p>
                <p class="mt-1 text-sm font-medium text-teal-700 dark:text-teal-400">
                    {{ __('Grow and protect your business on Google.') }}
                </p>
            </div>
            @if ($status !== null)
                <span class="inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold ring-1 {{ $statusTone }}" data-manager-status="{{ $status }}">
                    {{ $statusLabel }}
                </span>
            @endif
        </div>

        @if (($briefing['empty'] ?? false) === true)
            <div class="rounded-lg bg-gray-50 px-4 py-6 dark:bg-gray-950">
                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $briefing['summary_line'] ?? '' }}</p>
                @foreach (($briefing['found'] ?? []) as $item)
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $item['text'] }}</p>
                @endforeach
                @foreach (($briefing['needs_you'] ?? []) as $item)
                    @php $url = $this->linkUrl($item['link']); @endphp
                    @if ($url !== null)
                        <a href="{{ $url }}" class="mt-3 inline-flex items-center gap-2 rounded-lg bg-teal-600 px-3 py-2 text-sm font-medium text-white hover:bg-teal-500">
                            {{ $item['title'] }}
                        </a>
                    @endif
                @endforeach
            </div>
        @else
            <div class="space-y-5">
                <div>
                    <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                        {{ __('What I found') }}
                    </h3>
                    <p class="mt-1 text-sm font-medium text-gray-900 dark:text-white">
                        {{ $briefing['summary_line'] ?? '' }}
                    </p>
                    @if (count($briefing['found'] ?? []) > 0)
                        <ul class="mt-2 space-y-1">
                            @foreach ($briefing['found'] as $item)
                                <li class="flex items-start gap-2 text-sm text-gray-700 dark:text-gray-300">
                                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full {{ $item['tone'] === 'danger' ? 'bg-red-500' : 'bg-teal-500' }}"></span>
                                    {{ $item['text'] }}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>

                @if (count($briefing['handled'] ?? []) > 0)
                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            {{ __('What Greplio handled') }}
                        </h3>
                        <div class="mt-2 flex flex-wrap gap-2">
                            @foreach ($briefing['handled'] as $item)
                                <span class="inline-flex items-center gap-1.5 rounded-lg bg-gray-50 px-3 py-1.5 text-sm text-gray-700 ring-1 ring-gray-200 dark:bg-gray-950 dark:text-gray-300 dark:ring-gray-800">
                                    <span class="font-semibold text-teal-700 dark:text-teal-400">{{ $item['value'] }}</span>
                                    {{ $item['label'] }}
                                    <span class="text-xs text-gray-400 dark:text-gray-500">({{ $item['period'] }})</span>
                                </span>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (count($briefing['needs_you'] ?? []) > 0)
                    <div>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            {{ __('Needs you') }}
                        </h3>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($briefing['needs_you'] as $item)
                                @php $url = $this->linkUrl($item['link']); @endphp
                                <a
                                    href="{{ $url }}"
                                    class="group flex items-start justify-between gap-3 rounded-lg bg-gray-50 px-3 py-2.5 ring-1 ring-gray-200 hover:bg-gray-100 dark:bg-gray-950 dark:ring-gray-800 dark:hover:bg-gray-900"
                                    data-manager-needs-you="{{ $item['key'] }}"
                                >
                                    <span>
                                        <span class="block text-sm font-medium text-gray-900 dark:text-white">
                                            {{ $item['title'] }}
                                        </span>
                                        @if (filled($item['detail'] ?? ''))
                                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $item['detail'] }}</span>
                                        @endif
                                    </span>
                                    <span class="inline-flex shrink-0 items-center rounded-full px-2 py-0.5 text-xs font-bold {{ $item['tone'] === 'danger' ? 'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-400' : 'bg-teal-50 text-teal-700 dark:bg-teal-500/10 dark:text-teal-400' }}">
                                        {{ $item['count'] }}
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endif

                @if (($briefing['next_opportunity'] ?? null) !== null)
                    @php
                        $opportunity = $briefing['next_opportunity'];
                        $opportunityUrl = $this->linkUrl($opportunity['link']);
                    @endphp
                    <div class="rounded-lg bg-teal-50 px-4 py-3 ring-1 ring-teal-100 dark:bg-teal-500/10 dark:ring-teal-500/20" data-manager-next-opportunity>
                        <h3 class="text-xs font-bold uppercase tracking-wider text-teal-700 dark:text-teal-400">
                            {{ __('Greplio\'s priority') }}
                        </h3>
                        <p class="mt-1 text-sm font-medium text-gray-900 dark:text-white">{{ $opportunity['title'] }}</p>
                        @php $explanation = $briefing['executive_explanation'] ?? null; @endphp
                        @if ($explanation !== null)
                            <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">{{ $explanation['priority_summary'] }}</p>
                            <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">{{ __('Why now') }}: {{ $explanation['why_now'] }}</p>
                            @if (($explanation['greplio_already_did'] ?? null) !== null)
                                <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">{{ __('What Greplio already did') }}: {{ $explanation['greplio_already_did'] }}</p>
                            @endif
                            @if (($explanation['after_you_act'] ?? null) !== null)
                                <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">{{ __('After you act') }}: {{ $explanation['after_you_act'] }}</p>
                            @endif
                            @if (($explanation['caveat'] ?? null) !== null)
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $explanation['caveat'] }}</p>
                            @endif
                        @else
                            <p class="mt-0.5 text-sm text-gray-600 dark:text-gray-300">{{ $opportunity['text'] }}</p>
                            @if (($opportunity['why_now'] ?? null) !== null)
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $opportunity['why_now'] }}</p>
                            @endif
                        @endif
                        @if ($opportunityUrl !== null)
                            <a href="{{ $opportunityUrl }}" class="mt-2 inline-flex items-center gap-1.5 text-sm font-medium text-teal-700 hover:text-teal-600 dark:text-teal-400">
                                {{ __('Open') }}
                                <span aria-hidden="true">&rarr;</span>
                            </a>
                        @endif
                    </div>
                @endif

                @if (($briefing['trust_summary']['customer_visible_signal'] ?? null) !== null)
                    <div class="rounded-lg bg-gray-50 px-4 py-2.5 ring-1 ring-gray-100 dark:bg-white/5 dark:ring-white/10" data-manager-trust>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $briefing['trust_summary']['customer_visible_signal'] }}</p>
                    </div>
                @endif
                @if (($briefing['proof_summary']['dashboard_line'] ?? null) !== null)
                    <div class="rounded-lg bg-gray-50 px-4 py-2.5 ring-1 ring-gray-100 dark:bg-white/5 dark:ring-white/10" data-manager-proof>
                        <p class="text-xs text-gray-500 dark:text-gray-400">{{ $briefing['proof_summary']['dashboard_line'] }}</p>
                    </div>
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
