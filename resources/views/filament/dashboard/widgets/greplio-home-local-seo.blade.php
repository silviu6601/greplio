<div class="w-full" style="grid-column: 1 / -1;">
<x-filament::section
    class="w-full"
    :heading="__('Local SEO health')"
    :description="__('How each location’s Google presence looks from verified profile facts, your real reviews and the businesses that actually appear beside you.')"
>
    @php($rows = $this->rows())

    @if ($rows === [])
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('No locations to report yet.') }}</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                        <th class="py-2 pr-4 font-medium">{{ __('Location') }}</th>
                        <th class="py-2 pr-4 font-medium">{{ __('Health') }}</th>
                        <th class="py-2 pr-4 font-medium">{{ __('Biggest opportunity') }}</th>
                        <th class="py-2 font-medium"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                    @foreach (array_slice($rows, 0, 5) as $row)
                        <tr>
                            <td class="py-3 pr-4 font-medium text-gray-950 dark:text-white">{{ $row['location_name'] }}</td>
                            <td class="py-3 pr-4">
                                <span class="rounded-full px-2 py-0.5 text-xs {{ match ($row['overall_state']) {
                                    'needs_attention' => 'bg-rose-50 text-rose-700 dark:bg-rose-950 dark:text-rose-300',
                                    'opportunity' => 'bg-amber-50 text-amber-700 dark:bg-amber-950 dark:text-amber-300',
                                    'strong' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300',
                                    default => 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-300',
                                } }}">
                                    {{ $row['overall_label'] }}
                                </span>
                            </td>
                            <td class="py-3 pr-4 text-gray-700 dark:text-gray-200">
                                {{ $row['top_opportunity']['title'] ?? __('No important change right now') }}
                            </td>
                            <td class="py-3 text-right">
                                @if ($row['cta_url'])
                                    <x-filament::button tag="a" :href="$row['cta_url']" size="sm" color="gray">
                                        {{ $row['cta_label'] }}
                                    </x-filament::button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if (count($rows) > 5)
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                {{ trans_choice(':count more location|:count more locations', count($rows) - 5, ['count' => count($rows) - 5]) }}
            </p>
        @endif
    @endif
</x-filament::section>
</div>
