<div>
    @if ($state !== 'ready')
        <div @if ($state === 'preparing') wire:poll.15s @endif>
            <x-greplio.section :title="match ($state) {
                'preparing' => __('Local search research is starting'),
                'failed' => __('The analysis did not finish'),
                'paused' => __('New analyses are paused'),
                'needs_profile' => __('I need your Google profile first'),
                default => __('Local search and competitor research'),
            }">
                <p class="greplio-body" role="status">{{ match ($state) {
                    'preparing' => __('Your business information is ready. I am collecting what customers search for, who you compete with and where you appear on the map. This usually takes a few minutes.'),
                    'failed' => __('Nothing was lost. You can try again now.'),
                    'paused' => __('I cannot collect new search data right now. Your profile is saved, and you can start the analysis once collection is back on.'),
                    'needs_profile' => $connectUrl ? __('Connect Google so I know which business to analyze.') : __('I have not read your Google profile yet. I can read it now and start the analysis.'),
                    default => __('I will use your Google profile to find what customers search for, who you compete with and where you appear on the map.'),
                } }}</p>

                @if (! $canManage && $state !== 'preparing')
                    <p class="greplio-supporting">{{ __('Ask someone who manages this business to do this.') }}</p>
                @elseif ($state !== 'preparing')
                    @if ($connectUrl && $state === 'needs_profile')
                        <x-filament::button tag="a" :href="$connectUrl" class="min-h-11">{{ __('Connect Google') }}</x-filament::button>
                    @else
                        <x-filament::button wire:click="start" wire:loading.attr="disabled" wire:target="start" class="min-h-11">
                            {{ $state === 'not_started' ? __('Start research') : __('Try again') }}
                        </x-filament::button>
                    @endif
                @endif
            </x-greplio.section>
        </div>
    @endif
</div>
