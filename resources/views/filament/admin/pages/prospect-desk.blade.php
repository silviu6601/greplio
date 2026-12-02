<x-filament-panels::page>
    @php($currentSearch = $this->searchUuid ? $this->currentSearch() : null)

    <x-filament::section>
        <x-slot name="heading">{{ __('Analyze one public business') }}</x-slot>
        <x-slot name="description">{{ __('No mass scans. Select one exact listing, inspect the evidence, then prepare a draft only.') }}</x-slot>

        <form wire:submit="search" class="grid gap-4 lg:grid-cols-3">
            <div>
                <label for="admin-prospect-query" class="greplio-field-label">{{ __('Business name') }}</label>
                <input id="admin-prospect-query" wire:model="query" type="text" maxlength="200" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">
                @error('query') <p class="greplio-field-error">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="admin-prospect-city" class="greplio-field-label">{{ __('City') }}</label>
                <input id="admin-prospect-city" wire:model="city" type="text" maxlength="120" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">
                @error('city') <p class="greplio-field-error">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="admin-prospect-url" class="greplio-field-label">{{ __('Full Maps link') }}</label>
                <input id="admin-prospect-url" wire:model="mapsUrl" type="url" maxlength="2000" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">
                @error('mapsUrl') <p class="greplio-field-error">{{ $message }}</p> @enderror
            </div>
            <div class="lg:col-span-3">
                <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="search">{{ __('Search public listings') }}</x-filament::button>
            </div>
        </form>
    </x-filament::section>

    @if ($currentSearch?->candidates)
        <x-filament::section>
            <x-slot name="heading">{{ __('Select the exact listing') }}</x-slot>
            <div class="space-y-3">
                @foreach ($currentSearch->candidates as $candidate)
                    <div wire:key="admin-candidate-{{ $candidate['key'] }}" class="flex flex-col gap-3 rounded-xl border border-gray-200 p-4 dark:border-white/10 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <p class="font-bold">{{ $candidate['name'] }}</p>
                            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $candidate['address'] }}</p>
                            <p class="greplio-supporting">{{ $candidate['category'] ?: __('Category not observed') }}</p>
                        </div>
                        <x-filament::button wire:click="generate('{{ $candidate['key'] }}')" size="sm">{{ __('Generate analysis') }}</x-filament::button>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    <x-filament::section>
        <x-slot name="heading">{{ __('Prospect reports') }}</x-slot>
        <x-slot name="description">{{ __('Status, evidence, costs, report links, drafts and conversion state.') }}</x-slot>
        <div class="space-y-3">
            @forelse ($this->reports() as $report)
                <article wire:key="prospect-report-{{ $report->id }}" class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-bold">{{ $report->business_name }}</h3>
                                <x-filament::badge color="gray">{{ str_replace('_', ' ', $report->status) }}</x-filament::badge>
                                <x-filament::badge color="gray">{{ str_replace('_', ' ', $report->analysis_status) }}</x-filament::badge>
                            </div>
                            <p class="greplio-supporting">{{ $report->address }}</p>
                            <p class="mt-2 text-sm">{{ $report->summary ?: $report->error_message }}</p>
                            <p class="greplio-supporting mt-2">
                                {{ __('Provider cost') }}: ${{ number_format((float) $report->actual_provider_cost_usd, 4) }}
                                · {{ __('AI cost') }}: ${{ number_format((float) $report->estimated_ai_cost_usd, 4) }}
                                · {{ __('Observed') }}: {{ $report->observed_at?->toDateTimeString() ?? __('Not ready') }}
                            </p>
                            @if ($report->coverage_summary)
                                <p class="greplio-supporting mt-1">
                                    {{ __('Coverage') }}:
                                    {{ data_get($report->coverage_summary, 'numerator', 0) }}/{{ data_get($report->coverage_summary, 'denominator', 0) }}
                                    · {{ count((array) $report->section_analysis) }} {{ __('sections') }}
                                    · {{ count((array) $report->opportunities) }} {{ __('opportunities') }}
                                    · {{ __('website') }}: {{ data_get($report->website_evidence, 'status', __('not collected')) }}
                                </p>
                            @endif
                        </div>
                        <div class="flex flex-col gap-2 sm:flex-row">
                            @if ($report->isPubliclyAvailable())
                                <x-filament::button wire:click="openReport({{ $report->id }})" size="sm">{{ __('Open report') }}</x-filament::button>
                                <x-filament::button wire:click="createOutreach({{ $report->id }})" color="gray" size="sm">{{ __('Prepare draft') }}</x-filament::button>
                                <x-filament::button wire:click="revoke({{ $report->id }})" color="danger" size="sm">{{ __('Revoke') }}</x-filament::button>
                            @endif
                        </div>
                    </div>

                    @if ($report->outreachDrafts->first())
                        <details class="mt-3 rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                            <summary class="cursor-pointer font-semibold">{{ __('Latest outreach draft — not sent') }}</summary>
                            <pre class="mt-2 whitespace-pre-wrap font-sans text-sm">{{ $report->outreachDrafts->first()->body }}</pre>
                            <p class="greplio-supporting mt-2">{{ __('Evidence keys') }}: {{ implode(', ', (array) $report->outreachDrafts->first()->evidence_keys) }}</p>
                        </details>
                    @endif
                </article>
            @empty
                <p class="greplio-supporting">{{ __('No prospect reports yet.') }}</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
