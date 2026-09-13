<x-filament-widgets::widget>
    @php $context = $this->demoContext(); @endphp
    @if ($context !== null)
        <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 ring-1 ring-amber-600/10 sm:p-4 dark:border-amber-500/30 dark:bg-amber-500/10" data-greplio-demo-banner>
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <div class="flex items-start gap-3">
                    <span class="mt-0.5 inline-flex shrink-0 items-center gap-1 rounded-full bg-amber-600 px-2.5 py-1 text-xs font-bold uppercase tracking-wide text-white dark:bg-amber-500 dark:text-gray-950">
                        {{ __('Demo') }}
                    </span>
                    <div>
                        <p class="text-sm font-semibold text-gray-950 dark:text-white">{{ $context['tenant_name'] }} — {{ __('Sample data only') }}</p>
                        <p class="mt-1 hidden text-sm text-gray-700 sm:block dark:text-gray-300">
                            {{ __('This workspace contains synthetic sample data so you can explore Greplio. Publishing, replies, review requests and external notifications are blocked here.') }}
                        </p>
                        <p class="mt-1 text-sm text-gray-700 sm:hidden dark:text-gray-300">
                            {{ __('Sample data only. External writes are blocked here.') }}
                        </p>
                    </div>
                </div>
                @if ($context['cta_url'])
                    <a href="{{ $context['cta_url'] }}" class="inline-flex shrink-0 items-center gap-2 rounded-md bg-gray-950 px-4 py-2 text-sm font-semibold text-white hover:bg-gray-800 dark:bg-white dark:text-gray-950 dark:hover:bg-gray-200" data-demo-conversion-cta>
                        {{ $context['cta_label'] }}
                        <x-filament::icon icon="heroicon-o-arrow-right" class="h-4 w-4" />
                    </a>
                @endif
            </div>
        </div>
    @endif
</x-filament-widgets::widget>
