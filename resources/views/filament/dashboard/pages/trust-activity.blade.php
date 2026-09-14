<x-filament-panels::page>
<div class="space-y-4">
    <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <div class="grid gap-3 sm:grid-cols-4">
            <select wire:model.live="filterActionType" class="rounded border-gray-300 text-sm">
                <option value="">All action types</option>
                @foreach (($summary['filters']['action_types'] ?? []) as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            <select wire:model.live="filterEventType" class="rounded border-gray-300 text-sm">
                <option value="">All stages</option>
                @foreach (($summary['filters']['event_types'] ?? []) as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            <select wire:model.live="filterActorType" class="rounded border-gray-300 text-sm">
                <option value="">Greplio / human / provider</option>
                @foreach (($summary['filters']['actor_types'] ?? []) as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
            <select wire:model.live="filterDays" class="rounded border-gray-300 text-sm">
                <option value="7">Last 7 days</option>
                <option value="30">Last 30 days</option>
                <option value="90">Last 90 days</option>
            </select>
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Greplio activity</h2>
            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $summary['count'] ?? 0 }} event(s) shown. Prepared, approved, executed, verified, and outcome remain distinct facts.</p>
        </div>
        <div class="divide-y divide-gray-950/5 dark:divide-white/5">
            @forelse (($summary['records'] ?? collect()) as $record)
                <div class="flex flex-wrap items-start justify-between gap-2 px-4 py-3">
                    <div>
                        <p class="text-sm text-gray-900 dark:text-white">
                            <span class="font-medium">{{ ucwords(str_replace('_', ' ', (string) $record->event_type)) }}</span>
                            <span class="text-gray-400">· {{ str_replace('_', ' ', (string) $record->action_type) }}</span>
                            @if ($record->location !== null)
                                <span class="text-gray-400">· {{ $record->location->name }}</span>
                            @endif
                        </p>
                        @if ($record->decision_reason !== null)
                            <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $record->decision_reason }}</p>
                        @endif
                        @if (($record->verification_state ?? null) !== null)
                            <p class="mt-0.5 text-xs text-gray-400">Verification: {{ $record->verification_state }}</p>
                        @endif
                    </div>
                    <p class="text-xs text-gray-400">{{ $record->occurred_at?->format('M j, H:i') ?? $record->created_at->format('M j, H:i') }}</p>
                </div>
            @empty
                <div class="px-4 py-6 text-sm text-gray-400">No activity recorded for the selected filters yet.</div>
            @endforelse
        </div>
    </div>
</div>
</x-filament-panels::page>
