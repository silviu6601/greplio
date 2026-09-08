<x-filament-panels::page>
    @php $state = $this->demoState(); @endphp

    <div class="grid gap-6 lg:grid-cols-2">
        <x-filament::section>
            <div class="space-y-4">
                <span class="inline-flex rounded-full bg-amber-600 px-2.5 py-1 text-xs font-bold uppercase tracking-wide text-white dark:bg-amber-500 dark:text-gray-950">{{ __('Demo / sample data') }}</span>
                <h2 class="text-lg font-semibold text-gray-950 dark:text-white">{{ __('See Greplio working before you connect Google') }}</h2>
                <p class="text-sm text-gray-700 dark:text-gray-300">
                    {{ __('You will get your own isolated sample workspace with a multi-location sample business: reviews, profile health, Google post drafts, a prepared reply, manager findings and HQ views — using the same Greplio pages you will use for your real business.') }}
                </p>
                <p class="text-sm font-medium text-gray-800 dark:text-gray-200">{{ __('Explore a sample Greplio workspace: see what Greplio found, what it prepared, what needs you, and how outcomes are tracked afterward.') }}</p>
                <ul class="space-y-2 text-sm text-gray-700 dark:text-gray-300">
                    <li class="flex gap-2"><x-filament::icon icon="heroicon-o-check-circle" class="h-5 w-5 text-emerald-600" /> {{ __('Clearly labeled DEMO / SAMPLE DATA everywhere') }}</li>
                    <li class="flex gap-2"><x-filament::icon icon="heroicon-o-check-circle" class="h-5 w-5 text-emerald-600" /> {{ __('No Google connection, no provider calls, no external sends') }}</li>
                    <li class="flex gap-2"><x-filament::icon icon="heroicon-o-check-circle" class="h-5 w-5 text-emerald-600" /> {{ __('Publishing and reply actions are blocked with an explanation') }}</li>
                    <li class="flex gap-2"><x-filament::icon icon="heroicon-o-check-circle" class="h-5 w-5 text-emerald-600" /> {{ __('Local Visibility and Outcome pages include synthetic sample data') }}</li>
                </ul>
                @if (($state['provisioned'] ?? false) && ($state['demo_url'] ?? null))
                    <div class="rounded-md bg-emerald-50 px-3 py-2 text-sm text-emerald-800 ring-1 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-200">
                        {{ __('Your sample workspace is ready.') }}
                    </div>
                @endif
                <div class="flex flex-wrap gap-3">
                    <button type="button" wire:click="openDemo" class="inline-flex items-center gap-2 rounded-md bg-teal-700 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-teal-800 dark:bg-teal-500 dark:text-gray-950 dark:hover:bg-teal-400" data-demo-open-cta>
                        <x-filament::icon icon="heroicon-o-play" class="h-4 w-4" />
                        {{ ($state['provisioned'] ?? false) ? __('Open my sample business') : __('Explore a sample business') }}
                    </button>
                    <a href="{{ $this->realBusinessUrl() }}" class="inline-flex items-center rounded-md border border-gray-200 px-4 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
                        {{ __('Set up my real business instead') }}
                    </a>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('The sample workspace never touches your real business data.') }}</p>
            </div>
        </x-filament::section>

        <x-filament::section>
            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ __('Two-minute demo path') }}</p>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('A short recommended route through the real product pages, all on sample data.') }}</p>
            @if (($state['provisioned'] ?? false) && count($state['path'] ?? []) > 0)
                <ol class="mt-3 space-y-2 text-sm text-gray-700 dark:text-gray-300">
                    @foreach ($state['path'] as $step)
                        <li class="flex items-start gap-3">
                            <span class="mt-1 flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-teal-600 text-[11px] font-semibold text-white">{{ $loop->iteration }}</span>
                            <a href="{{ $step['url'] }}" class="underline decoration-teal-600/50 underline-offset-2 hover:text-teal-700 dark:hover:text-teal-300">{{ $step['label'] }}</a>
                        </li>
                    @endforeach
                </ol>
            @else
                <ol class="mt-3 space-y-3 text-sm text-gray-700 dark:text-gray-300">
                    <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-teal-600 text-xs font-semibold text-white">1</span>{{ __('See what Greplio found — a critical review and a local visibility gap') }}</li>
                    <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-teal-600 text-xs font-semibold text-white">2</span>{{ __('See what Greplio prepared — a reply draft and a Google post draft') }}</li>
                    <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-teal-600 text-xs font-semibold text-white">3</span>{{ __('See what needs you — approvals and profile details') }}</li>
                    <li class="flex gap-3"><span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-teal-600 text-xs font-semibold text-white">4</span>{{ __('See how outcomes are tracked — resolved issues and completed actions') }}</li>
                </ol>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
