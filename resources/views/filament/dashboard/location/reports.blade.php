<x-filament-panels::page>
    @php $summary = $this->month()['executive_summary']; @endphp

    <div class="greplio-page">
        <x-greplio.section :title="__('This month')" :note="now()->isoFormat('MMMM YYYY')">
            <ul class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                <li>{{ __('Weekly checks: :count', ['count' => $summary['weekly_cycles']]) }}</li>
                <li>{{ __('Changes prepared: :count', ['count' => $summary['prepared_actions']]) }}</li>
                <li>{{ __('Changes verified on Google: :count', ['count' => $summary['verified_external_actions']]) }}</li>
                @if ($summary['verified_simulated_actions'])<li>{{ __('Verified in a test only: :count', ['count' => $summary['verified_simulated_actions']]) }}</li>@endif
            </ul>
        </x-greplio.section>

        <section class="space-y-3" aria-labelledby="weekly-summaries">
            <h2 id="weekly-summaries" class="greplio-section-title">{{ __('Weekly summaries') }}</h2>
            {{ $this->table }}
            <x-filament::button tag="a" color="gray" :href="\App\Filament\Dashboard\Pages\WeeklySummary::getUrl(['location' => $this->locationId])" icon="heroicon-o-calendar-days" class="min-h-11">{{ __('Open weekly summaries') }}</x-filament::button>
        </section>

        @if ($this->hasGrowthReport())
            <x-greplio.section :title="__('Business Growth Report')">
                <x-filament::button tag="a" color="gray" :href="route('prospect-reports.mine')" icon="heroicon-o-chart-bar" class="min-h-11">{{ __('Open my report') }}</x-filament::button>
            </x-greplio.section>
        @endif
    </div>
</x-filament-panels::page>
