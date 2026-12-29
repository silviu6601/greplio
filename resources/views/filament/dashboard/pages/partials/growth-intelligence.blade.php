@php
    $check = $this->intelligence();
    $rows = $this->growthOpportunities();
    $manage = $this->canManage($location);
    $open = fn (array $row): bool => in_array($row['status']['state'], ['needs_confirmation', 'prepared'], true);
    $next = $rows->filter($open)->take(config('continuous_intelligence.rules.next_actions'));
    $labels = ['new_opportunity' => __('New'), 'resolved' => __('Resolved'), 'measurement' => __('Changed'), 'competitor' => __('Competitor'), 'new_information' => __('Newly observed'), 'unavailable' => __('Unavailable'), 'not_comparable' => __('Not comparable'), 'new_search' => __('New search')];
    $date = fn (?string $at): string => $at ? \Illuminate\Support\Carbon::parse($at)->isoFormat('LL') : __('never');
    $card = 'space-y-3 rounded-lg border border-gray-200 p-4 dark:border-white/10';
    $muted = 'text-sm text-gray-600 dark:text-gray-400';
@endphp

@if (! $check)
    <p class="{{ $muted }}" role="status">{{ $this->monitoringPaused() ? __('Checks are paused.') : __('No check has run yet. Choose “Check my opportunities now”. It uses information I already hold.') }}</p>
@else
    @if ($this->monitoringPaused())
        <p class="{{ $muted }}" role="status">{{ __('New measurements are paused. Your answers still update the recommendations.') }}</p>
    @endif

    @if ($check['simulated'] ?? false)
        <p class="rounded-lg border border-warning-500 p-3 text-sm font-semibold text-gray-800 dark:text-gray-200" role="note">{{ __('Test record: some competitor details on this page are simulated, not observed.') }}</p>
    @endif

    <section class="{{ $card }}" aria-labelledby="next-actions">
        <h2 id="next-actions" class="text-lg font-bold text-gray-950 dark:text-white">{{ __('Your next actions') }}</h2>
        @forelse ($next as $row)
            <p class="text-sm text-gray-800 dark:text-gray-200">
                <strong>{{ $loop->iteration }}.</strong>
                <a class="underline" href="#opportunity-{{ $row['model']->id }}">{{ $row['model']->title }}</a>
                <span class="text-gray-500">({{ $row['status']['label'] }})</span>
            </p>
        @empty
            <p class="{{ $muted }}">{{ __('Nothing needs your answer right now. I will check again on :date.', ['date' => $date($check['next_check_at'])]) }}</p>
        @endforelse
    </section>

    <section class="space-y-3" aria-labelledby="opportunities">
        <h2 id="opportunities" class="text-lg font-bold text-gray-950 dark:text-white">{{ __('Your growth opportunities') }}</h2>
        @forelse ($rows as $row)
            @php($item = $row['model'])
            <article id="opportunity-{{ $item->id }}" wire:key="opportunity-{{ $item->id }}" class="{{ $card }}">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <h3 class="font-bold text-gray-950 dark:text-white">{{ $item->title }}</h3>
                    <x-filament::badge :color="match ($item->priority) { 'high' => 'warning', 'medium' => 'info', default => 'gray' }">{{ __(ucfirst($item->priority).' priority') }}</x-filament::badge>
                </div>
                <p class="text-sm text-gray-800 dark:text-gray-200">{{ $item->summary }}</p>
                <p class="{{ $muted }}"><strong>{{ __('Why it matters:') }}</strong> {{ $item->why_it_matters }}</p>
                <p class="{{ $muted }}"><strong>{{ __('Next step:') }}</strong> {{ $item->recommended_improvement }}</p>

                @if (data_get($item->evidence, 'advice.note'))
                    <p class="text-sm text-gray-800 dark:text-gray-200"><strong>{{ __('For your business:') }}</strong> {{ $item->evidence['advice']['note'] }}</p>
                @endif
                @if (data_get($item->evidence, 'simulated'))
                    <x-filament::badge color="danger">{{ __('Based on simulated test data') }}</x-filament::badge>
                @endif

                <details class="text-sm text-gray-600 dark:text-gray-400">
                    <summary class="min-h-11 cursor-pointer py-2 font-semibold">{{ __('Evidence') }}</summary>
                    <ul class="list-inside list-disc space-y-1">
                        @if (data_get($item->evidence, 'measured_at'))
                            <li>{{ __('Map measured :date, :points points, :km km around you.', ['date' => $date($item->evidence['measured_at']), 'points' => $item->evidence['points'], 'km' => round($item->evidence['radius_meters'] / 1000, 1)]) }}</li>
                            <li>{{ __('Search intent: :intent', ['intent' => str_replace('_', ' ', $item->evidence['intent'])]) }}</li>
                        @endif
                        @if (data_get($item->evidence, 'competitor'))
                            <li>{{ $item->evidence['competitor']['name'] }}: {{ __(':reviews reviews, rating :rating', ['reviews' => $item->evidence['competitor']['review_count'] ?? __('unknown'), 'rating' => $item->evidence['competitor']['rating'] ?? __('unknown')]) }}</li>
                        @endif
                        @foreach ((array) data_get($item->evidence, 'competitors', []) as $competitor)
                            <li>{{ $competitor['name'] }}: {{ __(':reviews reviews', ['reviews' => $competitor['review_count']]) }}</li>
                        @endforeach
                        @if (data_get($item->evidence, 'quote'))
                            <li>{{ __('Your website says:') }} “{{ $item->evidence['quote'] }}”</li>
                        @endif
                        <li>{{ __('Evidence dated :date.', ['date' => $item->evidence_freshness_at?->isoFormat('LL')]) }}</li>
                    </ul>
                </details>

                @if ($row['prepared'])
                    <div class="rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                        <p class="font-semibold text-gray-700 dark:text-gray-300">{{ __('Prepared for you: :title', ['title' => $row['prepared']['title']]) }}</p>
                        <p class="mt-1 whitespace-pre-line text-gray-800 dark:text-gray-200">{{ $row['prepared']['text'] }}</p>
                        <p class="mt-1 text-gray-500">{{ __('Before approving, check that everything it names is something you offer. Nothing is published.') }}</p>
                    </div>
                @endif

                <p class="text-sm font-semibold text-gray-700 dark:text-gray-300">
                    {{ __('Status:') }} {{ $row['status']['label'] }}
                    @if ($row['status']['follow_up'])
                        · {{ __('I will check again around :date.', ['date' => $date($row['status']['follow_up'])]) }}
                    @endif
                </p>

                @if ($manage)
                    <div class="flex flex-wrap gap-2">
                        @if (in_array($row['status']['state'], ['needs_confirmation', 'deferred'], true))
                            <x-filament::button size="sm" class="min-h-11" wire:click="answer({{ $item->id }}, 'yes')" wire:loading.attr="disabled">{{ $item->type === 'information_inconsistency' ? __('Yes, we are open') : (data_get($item->evidence, 'source') === 'category' ? __('Yes, it describes us') : __('Yes, we offer it')) }}</x-filament::button>
                            <x-filament::button size="sm" class="min-h-11" color="gray" wire:click="answer({{ $item->id }}, 'no')" wire:loading.attr="disabled">{{ __('No') }}</x-filament::button>
                            <x-filament::button size="sm" class="min-h-11" color="gray" wire:click="answer({{ $item->id }}, 'later')" wire:loading.attr="disabled">{{ __('Ask me later') }}</x-filament::button>
                        @endif
                        @if ($item->type === 'unconfirmed_service' && data_get($item->evidence, 'source') !== 'category' && $location->isGoogleConnected() && in_array($row['status']['state'], ['prepared', 'approved'], true))
                            <x-filament::button size="sm" class="min-h-11" wire:click="prepareChange({{ $item->id }})" wire:loading.attr="disabled">{{ __('Prepare the profile change') }}</x-filament::button>
                        @endif
                        @if (in_array($row['status']['state'], ['prepared', 'declined'], true))
                            <x-filament::button size="sm" class="min-h-11" wire:click="decide({{ $item->id }}, true)" wire:loading.attr="disabled">{{ __('Approve this wording') }}</x-filament::button>
                        @endif
                        @if (in_array($row['status']['state'], ['prepared', 'approved'], true))
                            <x-filament::button size="sm" class="min-h-11" color="gray" wire:click="decide({{ $item->id }}, false)" wire:loading.attr="disabled">{{ __('Decline') }}</x-filament::button>
                        @endif
                    </div>
                @endif
            </article>
        @empty
            <p class="{{ $muted }}">{{ __('No opportunity is supported by the current evidence.') }}</p>
        @endforelse
    </section>

    <section class="{{ $card }}" aria-labelledby="searches">
        <h2 id="searches" class="text-lg font-bold text-gray-950 dark:text-white">{{ __('New searches I am watching') }}</h2>
        @php($searches = collect(app(\App\Services\ContinuousIntelligence\KeywordLifecycle::class)->rows($check['observation'])))
        @php($states = ['actionable' => __('Opportunity to act on'), 'monitoring' => __('Measured, being watched'), 'awaiting_map' => __('Waiting for a map measurement'), 'awaiting_demand' => __('Waiting for a demand measurement'), 'measured' => __('Demand measured'), 'demand_unavailable' => __('Demand unavailable'), 'map_unavailable' => __('Map measurement unavailable'), 'requires_confirmation' => __('Needs your confirmation'), 'discovered' => __('Unchecked idea')])
        <p class="{{ $muted }}">{{ __('A search is checked for demand and then for your map position, once it fits your business. Demand estimates are for Google Search in the measured area, not Maps-only searches, visits or sales.') }}</p>
        <ul class="space-y-1 text-sm text-gray-800 dark:text-gray-200">
            @forelse ($searches->whereNotIn('state', ['discovered', 'rejected'])->sortBy(fn (array $s): int => array_search($s['state'], array_keys($states), true))->take(config('continuous_intelligence.limits.discovered_shown')) as $search)
                <li>“{{ $search['keyword'] }}” · <strong>{{ $states[$search['state']] }}</strong> · {{ $search['volume'] === null ? (($search['state'] === 'demand_unavailable') ? __('no demand data returned') : __('demand not measured yet')) : __(':count estimated monthly searches', ['count' => number_format($search['volume'])]) }} @if($search['reason']) · {{ __($search['reason']) }} @endif</li>
            @empty
                <li class="text-gray-600 dark:text-gray-400">{{ __('No new relevant search beyond the ones already tracked.') }}</li>
            @endforelse
        </ul>
        @if ($searches->where('state', 'discovered')->isNotEmpty())
            <details class="text-sm text-gray-600 dark:text-gray-400">
                <summary class="min-h-11 cursor-pointer py-2 font-semibold">{{ __('Unchecked ideas (not recommendations)') }}</summary>
                <ul class="list-inside list-disc">
                    @foreach ($searches->where('state', 'discovered')->take(config('continuous_intelligence.limits.discovered_shown')) as $search)
                        <li>“{{ $search['keyword'] }}” · {{ __($search['reason']) }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>

    <section class="{{ $card }}" aria-labelledby="competitors">
        <h2 id="competitors" class="text-lg font-bold text-gray-950 dark:text-white">{{ __('Comparable businesses') }}</h2>
        @forelse (array_slice(app(\App\Services\ContinuousIntelligence\CompetitorProfiles::class)->ranked($check['observation']['competitors'] ?? []), 0, config('continuous_intelligence.limits.competitors'), true) as $competitor)
            @php($from = fn (string $field): string => ($competitor['sources'][$field]['source'] ?? null) === 'simulated' ? ' ('.__('simulated').')' : '')
            <details class="text-sm text-gray-800 dark:text-gray-200">
                <summary class="min-h-11 cursor-pointer py-2 font-semibold">{{ $competitor['name'] }}</summary>
                <dl class="space-y-1">
                    <div><dt class="inline font-semibold">{{ __('Reviews:') }}</dt> <dd class="inline">{{ $competitor['reviews'] === null ? __('not observed') : __(':reviews reviews, rating :rating', ['reviews' => $competitor['reviews'], 'rating' => $competitor['rating'] ?? __('unknown')]) }}</dd></div>
                    <div><dt class="inline font-semibold">{{ __('Map visibility:') }}</dt> <dd class="inline">{{ collect($competitor['visibility'])->map(fn ($top, $keyword) => __('“:keyword” top three at :count points', ['keyword' => $keyword, 'count' => $top]))->implode('; ') }}</dd></div>
                    <div><dt class="inline font-semibold">{{ __('Categories:') }}</dt> <dd class="inline">{{ $competitor['categories'] ? implode(', ', $competitor['categories']).$from('categories') : __('not observed') }}</dd></div>
                    <div><dt class="inline font-semibold">{{ __('Services:') }}</dt> <dd class="inline">{{ $competitor['services'] ? implode(', ', $competitor['services']).$from('services') : __('not observed') }}</dd></div>
                    <div><dt class="inline font-semibold">{{ __('Products:') }}</dt> <dd class="inline">{{ $competitor['products'] ? implode(', ', $competitor['products']).$from('products') : __('not observed') }}</dd></div>
                    <div><dt class="inline font-semibold">{{ __('Opening hours:') }}</dt> <dd class="inline">{{ $competitor['hours'] ? collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])->map(fn ($day) => ucfirst(substr($day, 0, 3)).' '.($competitor['hours'][$day] ?? __('unknown')))->implode('; ').$from('hours') : __('not observed') }}</dd></div>
                    <div><dt class="inline font-semibold">{{ __('Posts:') }}</dt> <dd class="inline">{{ $competitor['posts'] ? __(':count found, latest :date', ['count' => $competitor['posts']['count'], 'date' => $date($competitor['posts']['latest_at'])]).$from('posts') : __('not observed') }}</dd></div>
                    <div><dt class="inline font-semibold">{{ __('Website:') }}</dt> <dd class="inline">{{ $competitor['website_info'] ? __(':count pages read', ['count' => $competitor['website_info']['pages']]).': '.implode('; ', array_slice($competitor['website_info']['titles'], 0, 3)) : __('not observed') }}</dd></div>
                </dl>
            </details>
        @empty
            <p class="{{ $muted }}">{{ __('No comparable business was seen in the measured searches.') }}</p>
        @endforelse
    </section>

    <section class="{{ $card }}" aria-labelledby="changes">
        <h2 id="changes" class="text-lg font-bold text-gray-950 dark:text-white">{{ __('What changed since the previous check') }}</h2>
        @if ($check['changes']['baseline'])
            <p class="{{ $muted }}">{{ __('This is the first check, so there is nothing earlier to compare with.') }}</p>
        @else
            <ul class="space-y-1 text-sm text-gray-800 dark:text-gray-200">
                @forelse ($check['changes']['items'] as $change)
                    <li><strong>{{ $labels[$change['kind']] }}:</strong> {{ $change['text'] }}</li>
                @empty
                    <li class="text-gray-600 dark:text-gray-400">{{ __('No evidence-backed change since the previous check.') }}</li>
                @endforelse
            </ul>
        @endif
    </section>

    <section class="{{ $card }}" aria-labelledby="working">
        <h2 id="working" class="text-lg font-bold text-gray-950 dark:text-white">{{ __('What I am working on') }}</h2>
        <ul class="space-y-1 text-sm text-gray-800 dark:text-gray-200">
            <li>{{ __('Last check: :date. Next weekly check: :next, when your subscription and Google connection are active.', ['date' => $date($check['checked_at']), 'next' => $date($check['next_check_at'])]) }}</li>
            @foreach (['ranking' => __('Map positions'), 'demand' => __('Search demand'), 'profile' => __('Profile details')] as $kind => $label)
                @if ($fresh = $check['plan']['freshness'][$kind] ?? null)
                    <li>{{ $label }}: {{ __('measured :date', ['date' => $date($fresh['observed_at'])]) }} · {{ $fresh['stale'] ? __('out of date') : __('current until :date', ['date' => $date($fresh['due_at'])]) }}</li>
                @endif
            @endforeach
            @if ($check['plan']['blocked'])
                <li>{{ __('Some information is missing or out of date. New measurements are on hold until they are approved; the older figures stay visible with their dates.') }}</li>
            @endif
            @if ($check['advice']['failed'] ?? false)
                <li>{{ __('I could not tailor the explanations to your business this time. I will try again at the next check.') }}</li>
            @endif
            @if ($check['status'] === 'partial')
                <li>{{ __('Part of the last check did not complete. I will try it again at the next check.') }}</li>
            @endif
            <li>{{ trans_choice(':count opportunity analyzed|:count opportunities analyzed', $rows->count()) }} · {{ trans_choice(':count waiting for you|:count waiting for you', $rows->filter($open)->count()) }} · {{ trans_choice(':count approved by you|:count approved by you', $rows->filter(fn ($row) => $row['status']['state'] === 'approved')->count()) }}</li>
        </ul>
    </section>
@endif
