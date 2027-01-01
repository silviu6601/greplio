@php
    $check = $this->intelligence();
    $rows = $this->growthOpportunities();
    $manage = $this->canManage($location);
    $open = fn (array $row): bool => in_array($row['status']['state'], ['needs_confirmation', 'prepared'], true);
    $next = $rows->filter($open)->take(config('continuous_intelligence.rules.next_actions'));
    $labels = ['new_opportunity' => __('New'), 'resolved' => __('Resolved'), 'measurement' => __('Changed'), 'competitor' => __('Competitor'), 'new_information' => __('Newly observed'), 'unavailable' => __('Unavailable'), 'not_comparable' => __('Not comparable'), 'new_search' => __('New search')];
    $date = fn (?string $at): string => $at ? \Illuminate\Support\Carbon::parse($at)->isoFormat('LL') : __('never');
    $card = 'space-y-3 greplio-card';
    $muted = 'text-sm text-gray-600 dark:text-gray-400';
@endphp

@if (! $check)
    <p class="greplio-card {{ $muted }}" role="status">{{ $this->monitoringPaused() ? __('Checks are paused.') : __('No check has run yet. Choose “Check my opportunities now”. It uses information I already hold.') }}</p>
@else
    @if ($this->monitoringPaused())
        <p class="{{ $muted }}" role="status">{{ __('New measurements are paused. Your answers still update the recommendations.') }}</p>
    @endif

    @if ($check['simulated'] ?? false)
        <p class="greplio-card border-warning-500 p-3 text-sm font-semibold text-gray-800 dark:text-gray-200" role="note">{{ __('Test record: some competitor details on this page are simulated, not observed.') }}</p>
    @endif

    <section class="{{ $card }}" aria-labelledby="next-actions">
        <h2 id="next-actions" class="greplio-section-title">{{ __('Your next actions') }}</h2>
        @forelse ($next as $row)
            <p class="text-sm text-gray-800 dark:text-gray-200">
                <strong>{{ $loop->iteration }}.</strong>
                <button type="button" class="min-h-11 text-left underline" wire:click="mountAction('reviewOpportunity', { id: {{ $row['model']->id }} })">{{ $row['model']->title }}</button>
                <span class="text-gray-500 dark:text-gray-400">({{ $row['status']['label'] }})</span>
            </p>
        @empty
            <p class="{{ $muted }}">{{ __('Nothing needs your answer right now. I will check again on :date.', ['date' => $date($check['next_check_at'])]) }}</p>
        @endforelse
    </section>

    <section class="space-y-3" aria-labelledby="opportunities">
        <h2 id="opportunities" class="greplio-section-title">{{ __('Your growth opportunities') }}</h2>
        {{ $this->table }}
    </section>

    <div class="flex flex-wrap gap-3">
        <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\Location\KeywordResearch::getUrl(['location' => $location->id])" icon="heroicon-o-magnifying-glass" class="min-h-11">{{ __('Searches I am watching') }}</x-filament::button>
        <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\Location\Competitors::getUrl(['location' => $location->id])" icon="heroicon-o-users" class="min-h-11">{{ __('Comparable businesses') }}</x-filament::button>
    </div>

    <div class="greplio-card greplio-list">
    <section class="space-y-3" aria-labelledby="changes">
        <h2 id="changes" class="greplio-section-title">{{ __('What changed since the previous check') }}</h2>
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

    <section class="space-y-3" aria-labelledby="working">
        <h2 id="working" class="greplio-section-title">{{ __('What I am working on') }}</h2>
        <ul class="space-y-1 text-sm text-gray-800 dark:text-gray-200">
            <li>{{ __('Last check: :date. Next weekly check: :next, when your subscription and Google connection are active.', ['date' => $date($check['checked_at']), 'next' => $date($check['next_check_at'])]) }}</li>
            @foreach (['ranking' => __('Map positions'), 'demand' => __('Search demand'), 'profile' => __('Profile details')] as $kind => $label)
                @if ($fresh = $check['plan']['freshness'][$kind] ?? null)
                    <li>
                        {{ $label }}: {{ $fresh['observed_at'] ? __('latest successful measurement :date', ['date' => $date($fresh['observed_at'])]) : __('not measured yet') }}
                        @if ($fresh['observed_at'])
                            @if (($fresh['oldest_observed_at'] ?? $fresh['observed_at']) !== $fresh['observed_at'])
                                · {{ __('oldest active measurement :date', ['date' => $date($fresh['oldest_observed_at'])]) }}
                            @endif
                            · {{ $fresh['stale'] ? __('out of date') : __('current until :date', ['date' => $date($fresh['due_at'])]) }}
                        @endif
                    </li>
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
    </div>
@endif
