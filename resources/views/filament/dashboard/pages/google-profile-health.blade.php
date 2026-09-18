<x-filament-panels::page>
    @if ($this->canonicalEnabled())
        {{-- Step 28B — one row per location; the plan lives in the right slide-over. --}}
        {{ $this->table }}
    @else
    <div class="space-y-6">
        @php $issues = $this->issues(); @endphp
        @if ($issues->isEmpty())
            <div class="rounded-lg border border-gray-950/10 bg-white px-6 py-10 text-center dark:border-white/10 dark:bg-white/5">
                <x-heroicon-o-check-circle class="mx-auto h-10 w-10 text-gray-400 dark:text-gray-500" />
                <h2 class="mt-3 text-base font-semibold text-gray-950 dark:text-white">{{ __('Your profiles look healthy.') }}</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Greplio did not find any missing, stale, or incomplete profile information right now.') }}</p>
            </div>
        @else
            <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-gray-950/10 bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                            <tr>
                                <th class="px-4 py-3 font-medium">{{ __('Location') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Health issue') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Why it matters') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Recommended action') }}</th>
                                <th class="px-4 py-3 font-medium">{{ __('Status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-950/5 dark:divide-white/5">
                            @foreach ($issues as $issue)
                                <tr class="align-top">
                                    <td class="px-4 py-3 font-medium text-gray-950 dark:text-white">{{ $issue['location_name'] }}</td>
                                    <td class="px-4 py-3 text-gray-800 dark:text-gray-200">{{ $issue['title'] }}</td>
                                    <td class="px-4 py-3 text-gray-500 dark:text-gray-400">{{ $issue['why'] }}</td>
                                    <td class="px-4 py-3">
                                        @if ($issue['action_type'] === \App\Services\Greplio\GoogleProfileHealthService::ACTION_CREATE_GOOGLE_POST)
                                            <a
                                                href="{{ $this->createGooglePostUrl() }}"
                                                class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-500"
                                            >
                                                <x-heroicon-o-paper-airplane class="h-3.5 w-3.5" />
                                                {{ $issue['action'] }}
                                            </a>
                                        @else
                                            <span class="inline-flex items-center rounded-lg bg-gray-100 px-3 py-1.5 text-xs font-medium text-gray-700 dark:bg-white/10 dark:text-gray-300">
                                                {{ $issue['action'] }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-full bg-amber-100 px-2.5 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-500/20 dark:text-amber-300">
                                            {{ __('Needs attention') }}
                                        </span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
    @endif
</x-filament-panels::page>
