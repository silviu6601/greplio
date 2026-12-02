<x-filament-panels::page>
    @php($registry = $this->registrySummary())

    <x-filament::section>
        <x-slot name="heading">{{ __('Capability registry') }}</x-slot>
        <x-slot name="description">{{ __('Source-controlled definitions are versioned separately from observed business values.') }}</x-slot>
        <dl class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                <dt class="greplio-supporting">{{ __('Registry version') }}</dt>
                <dd class="mt-1 font-bold">{{ $registry['version'] }}</dd>
            </div>
            <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                <dt class="greplio-supporting">{{ __('Base definitions') }}</dt>
                <dd class="mt-1 font-bold">{{ $registry['definitions'] }}</dd>
            </div>
            <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                <dt class="greplio-supporting">{{ __('Deprecated base definitions') }}</dt>
                <dd class="mt-1 font-bold">{{ $registry['deprecated'] }}</dd>
            </div>
        </dl>
        <p class="greplio-supporting mt-3">{{ implode(' · ', $registry['sections']) }}</p>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Connected audit history') }}</x-slot>
        <x-slot name="description">{{ __('Coverage is assessed definitions over applicable definitions, never an SEO score.') }}</x-slot>
        <div class="space-y-3">
            @forelse ($this->audits() as $audit)
                <article wire:key="audit-history-{{ $audit->id }}" class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
                        <div>
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="font-bold">{{ $audit->location?->name ?? __('Location unavailable') }}</h3>
                                <x-filament::badge color="gray">{{ str_replace('_', ' ', $audit->status) }}</x-filament::badge>
                                <x-filament::badge color="gray">{{ $audit->registry_version ?? __('legacy') }}</x-filament::badge>
                            </div>
                            <p class="greplio-supporting">{{ $audit->location?->tenant?->name }} · {{ $audit->finished_at?->toDateTimeString() ?? $audit->created_at?->toDateTimeString() }}</p>
                            <p class="mt-2 text-sm">{{ $audit->summary ?: $audit->error_message }}</p>
                            <p class="greplio-supporting mt-2">
                                {{ __('Coverage') }}:
                                {{ data_get($audit->coverage_summary, 'numerator', 0) }}/{{ data_get($audit->coverage_summary, 'denominator', 0) }}
                                · {{ __('Unknown') }}: {{ data_get($audit->coverage_summary, 'unknown_definitions', 0) }}
                                · {{ __('Catalogue complete') }}: {{ data_get($audit->coverage_summary, 'catalogue_pages_complete') ? __('yes') : __('no') }}
                                · {{ __('Website') }}: {{ data_get($audit->website_evidence, 'status', __('not collected')) }}
                            </p>
                        </div>
                    </div>
                    @if ($audit->section_analysis)
                        <details class="mt-3 rounded-lg bg-gray-50 p-3 dark:bg-white/5">
                            <summary class="cursor-pointer font-semibold">{{ __('Section coverage and decisions') }}</summary>
                            <div class="mt-3 grid gap-2 md:grid-cols-2">
                                @foreach ($audit->section_analysis as $section)
                                    <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                                        <p class="font-semibold">{{ $section['section'] }}</p>
                                        <p class="greplio-supporting mt-1">{{ $section['observed'] }} observed · {{ $section['unknown'] }} unknown · {{ $section['needs_confirmation'] }} confirmation</p>
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif
                </article>
            @empty
                <p class="greplio-supporting">{{ __('No comprehensive connected audits yet.') }}</p>
            @endforelse
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Public audit snapshots') }}</x-slot>
        <div class="space-y-2">
            @forelse ($this->publicReports() as $report)
                <div wire:key="public-audit-{{ $report->id }}" class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                    <div class="flex flex-wrap items-center gap-2">
                        <strong>{{ $report->business_name }}</strong>
                        <x-filament::badge color="gray">{{ $report->registry_version }}</x-filament::badge>
                        <span class="greplio-supporting">{{ $report->observed_at?->toDateTimeString() }}</span>
                    </div>
                    <p class="greplio-supporting mt-1">{{ data_get($report->coverage_summary, 'numerator', 0) }}/{{ data_get($report->coverage_summary, 'denominator', 0) }} assessed · {{ count((array) $report->section_analysis) }} sections · {{ count((array) $report->opportunities) }} opportunities</p>
                </div>
            @empty
                <p class="greplio-supporting">{{ __('No comprehensive public snapshots yet.') }}</p>
            @endforelse
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Capability discovery candidates') }}</x-slot>
        <x-slot name="description">{{ __('A changed catalogue becomes a research candidate. It never becomes an executable action automatically.') }}</x-slot>
        <div class="space-y-3">
            @forelse ($this->capabilityChanges() as $change)
                <article wire:key="capability-change-{{ $change->id }}" class="rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="font-bold">{{ $change->capability_key }}</h3>
                        <x-filament::badge color="gray">{{ str_replace('_', ' ', $change->change_type) }}</x-filament::badge>
                        <x-filament::badge color="gray">{{ $change->status }}</x-filament::badge>
                    </div>
                    <p class="greplio-supporting mt-1">{{ $change->category_key }} · {{ $change->region_code }} · {{ $change->language_code }} · {{ $change->created_at?->toDateTimeString() }}</p>
                    @if ($change->old_definition || $change->new_definition)
                        <details class="mt-2">
                            <summary class="cursor-pointer text-sm font-semibold">{{ __('Definition diff evidence') }}</summary>
                            <pre class="mt-2 overflow-x-auto whitespace-pre-wrap text-xs">{{ json_encode(['old' => $change->old_definition, 'new' => $change->new_definition], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                        </details>
                    @endif
                    @if ($change->status === 'pending')
                        <x-filament::button wire:click="validateCandidate({{ $change->id }})" size="sm" class="mt-3">{{ __('Validate') }}</x-filament::button>
                    @elseif ($change->status === 'validated')
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-filament::button wire:click="approveCandidate({{ $change->id }})" size="sm">{{ __('Approve') }}</x-filament::button>
                            <x-filament::button wire:click="rejectCandidate({{ $change->id }})" color="gray" size="sm">{{ __('Reject') }}</x-filament::button>
                        </div>
                    @endif
                </article>
            @empty
                <p class="greplio-supporting">{{ __('No capability changes detected.') }}</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-panels::page>
