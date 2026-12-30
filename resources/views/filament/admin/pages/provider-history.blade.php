<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">{{ __('Provider operations') }}</x-slot>
        <x-slot name="description">{{ __('Every chargeable DataForSEO request, with the business, market, language, task, duration, records and actual cost.') }}</x-slot>

        <x-filament::input.wrapper class="mb-3">
            <x-filament::input type="search" wire:model.live.debounce.400ms="search" :placeholder="__('Search endpoint, business, status, country or reference')" :aria-label="__('Search provider operations')" />
        </x-filament::input.wrapper>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs uppercase text-gray-500 dark:text-gray-400">
                        <th class="px-2 py-2">{{ __('When') }}</th>
                        <th class="px-2 py-2">{{ __('Endpoint') }}</th>
                        <th class="px-2 py-2">{{ __('Business') }}</th>
                        <th class="px-2 py-2">{{ __('Market') }}</th>
                        <th class="px-2 py-2">{{ __('Task') }}</th>
                        <th class="px-2 py-2">{{ __('Status') }}</th>
                        <th class="px-2 py-2">{{ __('Records') }}</th>
                        <th class="px-2 py-2">{{ __('Duration') }}</th>
                        <th class="px-2 py-2">{{ __('Cost') }}</th>
                        <th class="px-2 py-2">{{ __('Reference') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @forelse ($this->rows() as $row)
                        <tr>
                            <td class="px-2 py-2 whitespace-nowrap">{{ $row->created_at->format('Y-m-d H:i:s') }}</td>
                            <td class="px-2 py-2 break-all">{{ $row->endpoint }}</td>
                            <td class="px-2 py-2 break-all">{{ $row->business ?: '—' }}</td>
                            <td class="px-2 py-2 whitespace-nowrap">{{ $row->country_code ?: '—' }} / {{ $row->language_code ?: '—' }}</td>
                            <td class="px-2 py-2 break-all">{{ $row->task_id ?: '—' }}</td>
                            <td class="px-2 py-2">{{ $row->status }}</td>
                            <td class="px-2 py-2">{{ $row->returned_records ?? '—' }}</td>
                            <td class="px-2 py-2">{{ $row->duration_ms !== null ? $row->duration_ms.' ms' : '—' }}</td>
                            <td class="px-2 py-2">${{ number_format((float) ($row->cost_usd ?? $row->estimated_usd), 5) }}</td>
                            <td class="px-2 py-2 break-all">{{ $row->reference ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="px-2 py-4 text-gray-500 dark:text-gray-400">{{ __('No provider operations yet.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
