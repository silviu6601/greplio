<x-filament-panels::page>
<div class="space-y-6">
    <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Portfolio readiness</h2>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                    {{ $summary['readiness']['total_locations'] ?? 0 }} active locations ·
                    {{ $summary['readiness']['ready_locations'] ?? 0 }} ready ·
                    {{ $summary['readiness']['action_required_locations'] ?? 0 }} need setup ·
                    {{ $summary['readiness']['blocked_locations'] ?? 0 }} blocked ·
                    state: {{ str_replace('_', ' ', $summary['readiness']['portfolio_state'] ?? 'not_started') }}
                </p>
            </div>
            @if (($summary['go_live_at'] ?? null) !== null)
                <p class="text-xs text-gray-400">Go-live: {{ $summary['go_live_at'] }}</p>
            @endif
        </div>
        @if (count($summary['readiness']['blockers'] ?? []) > 0)
            <div class="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-200">
                <p class="font-medium">What needs attention</p>
                <ul class="mt-1 list-disc space-y-1 pl-5">
                    @foreach (array_slice($summary['readiness']['blockers'] ?? [], 0, 6) as $blocker)
                        <li>{{ $blocker['location_name'] }} — {{ $blocker['message'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Organization</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Choose an activation posture. Controlled autopilot only proposes settings — you confirm external auto-execution explicitly.</p>
            <div class="mt-3 space-y-2 text-sm">
                @foreach (App\Constants\GreplioSetupProfile::options() as $value => $label)
                    <label class="flex items-center gap-2">
                        <input type="radio" wire:model="profile" value="{{ $value }}" class="accent-primary-600">
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </div>
            <label class="mt-3 block text-xs text-gray-500 dark:text-gray-400">Default operations owner
                <select wire:model="defaultOperationsOwnerUserId" class="mt-1 w-full rounded border-gray-300 text-sm">
                    <option value="">No default — fall back to location manager / admin</option>
                    @foreach ($summary['tenant_users'] ?? [] as $userRow)
                        <option value="{{ $userRow['id'] }}">{{ $userRow['name'] }} ({{ $userRow['email'] }})</option>
                    @endforeach
                </select>
            </label>
            <div class="mt-3">
                <button type="button" wire:click="applyProfile" class="btn btn-sm">Apply profile</button>
            </div>
        </div>

        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Owners & notifications</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $summary['unassigned_tasks'] ?? 0 }} unassigned operational action(s) · {{ $summary['invitations_pending'] ?? 0 }} pending invitation(s).</p>
            <div class="mt-3 flex flex-wrap gap-2">
                <button type="button" wire:click="configureNotifications" class="btn btn-sm">Configure notification defaults</button>
                <a href="{{ url('/dashboard/'.filament()->getTenant()?->uuid.'/users') }}" class="btn btn-sm">Manage team</a>
            </div>
            <p class="mt-2 text-xs text-gray-400">After owners are configured, run task reconciliation from the operations loop — existing unassigned actions resolve to the canonical owner without recreating tasks.</p>
        </div>

        <div class="rounded-xl border border-gray-950/10 bg-white p-4 sm:col-span-2 dark:border-white/10 dark:bg-white/5">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Bulk location import</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">CSV columns: name, address, google_place_id, phone, website, timezone, language, external_location_key, manager_email, operations_owner_email. Up to 100 rows per run; preview before commit.</p>
            <textarea wire:model="csvContent" rows="5" class="mt-2 w-full rounded border-gray-300 font-mono text-xs" placeholder="name,address,google_place_id,phone,website,timezone,language,external_location_key,manager_email,operations_owner_email&#10;..."></textarea>
            <div class="mt-2 flex gap-2">
                <button type="button" wire:click="previewImport" class="btn btn-sm">Preview import</button>
                <button type="button" wire:click="importLocations" class="btn btn-sm btn-primary">Import valid rows</button>
            </div>
            @if (($importPreview ?? null) !== null)
                <div class="mt-3 rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5">
                    <p class="font-medium">Preview: {{ $importPreview['valid'] }} valid · {{ $importPreview['plan_capacity_exceeded'] ?? 0 }} over plan capacity · {{ $importPreview['duplicate'] }} duplicate · {{ $importPreview['existing_location'] }} existing · {{ $importPreview['missing_required_data'] }} missing data · {{ $importPreview['invalid_timezone'] }} bad timezone · {{ $importPreview['invalid_google_id'] }} bad Google ID · {{ $importPreview['unknown_owner'] }} unknown owner</p>
                    @if (($importPreview['capacity']['unlimited'] ?? false) === false)
                        <p class="mt-1 text-xs text-gray-500">{{ __('Location capacity') }}: {{ $importPreview['capacity']['current'] }} / {{ $importPreview['capacity']['max'] }} {{ __('used') }}.</p>
                    @endif
                </div>
            @endif
            @if (($importResult ?? null) !== null)
                <div class="mt-3 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-200">
                    Imported {{ $importResult['locations_created'] }} locations · {{ $importResult['owners_assigned'] }} owners assigned · {{ $importResult['invitations_created'] }} invitations created.
                </div>
            @endif
        </div>

        <div class="rounded-xl border border-gray-950/10 bg-white p-4 sm:col-span-2 dark:border-white/10 dark:bg-white/5">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Automation posture</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Proposed settings for the selected profile. External auto-execution (review-request sends, Google post publishing) requires the checkbox below and the global feature gates.</p>
            <div class="mt-2 text-sm">
                @foreach (($summary['autonomy_proposal']['proposed'] ?? []) as $actionType => $mode)
                    <p class="text-gray-700 dark:text-gray-300">{{ str_replace('_', ' ', $actionType) }}: {{ str_replace('_', ' ', $mode) }}</p>
                @endforeach
            </div>
            @if (($summary['autonomy_proposal']['requires_external_autonomy_confirmation'] ?? false))
                <label class="mt-3 flex items-center gap-2 text-sm font-medium text-amber-800 dark:text-amber-200">
                    <input type="checkbox" wire:model="confirmedExternalAutonomy" class="rounded border-amber-400">
                    I understand Greplio may send review requests and publish validated Google posts automatically within limits.
                </label>
            @endif
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-gray-950/10 bg-white dark:border-white/10 dark:bg-white/5">
        <div class="border-b border-gray-950/10 px-4 py-3 dark:border-white/10">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Location readiness</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-950/10 text-left text-xs uppercase tracking-wider text-gray-500 dark:border-white/10">
                        <th class="px-4 py-2">Location</th>
                        <th class="px-4 py-2">Overall</th>
                        <th class="px-4 py-2">Google</th>
                        <th class="px-4 py-2">Review data</th>
                        <th class="px-4 py-2">Customer source</th>
                        <th class="px-4 py-2">Operations owner</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse (($summary['readiness']['locations'] ?? []) as $row)
                        <tr class="border-b border-gray-950/5 dark:border-white/5">
                            <td class="px-4 py-2 font-medium">{{ $row['location_name'] }}</td>
                            <td class="px-4 py-2">{{ str_replace('_', ' ', $row['overall_state']) }}</td>
                            <td class="px-4 py-2">{{ str_replace('_', ' ', $row['dimensions']['google_connection']['state']) }}</td>
                            <td class="px-4 py-2">{{ str_replace('_', ' ', $row['dimensions']['review_data']['state']) }}</td>
                            <td class="px-4 py-2">{{ str_replace('_', ' ', $row['dimensions']['customer_data_source']['state']) }}</td>
                            <td class="px-4 py-2">{{ str_replace('_', ' ', $row['dimensions']['operations_owner']['state']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-4 text-gray-400">No active locations yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="rounded-xl border border-primary-300 bg-primary-50 p-4 dark:border-primary-500/30 dark:bg-primary-500/10">
        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Activate Greplio</h2>
        <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">Activation queues canonical manager work (reviews, issues, review growth, HQ) per location. Existing baseline data is reused — no duplicate campaigns, tasks, or reviews.</p>
        <button type="button" wire:click="activate" class="btn btn-primary mt-3">Activate Greplio</button>
        @if (($summary['go_live_state'] ?? null) !== null)
            <p class="mt-2 text-xs text-gray-500">Current state: {{ str_replace('_', ' ', $summary['go_live_state']) }}</p>
        @endif
    </div>

    <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">External review sources (optional)</h2>
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Google remains your primary channel. Adding read-only sources (e.g., Yelp) adds reputation intelligence. External sources never enable automatic replies or publishing in V1.</p>
        <div class="mt-2 text-sm">
            <p class="text-gray-700 dark:text-gray-300">
                Sources connected: {{ $summary['multi_source']['sources_connected'] ?? 0 }} ·
                Locations with source gaps: {{ count($summary['multi_source']['locations_with_source_gaps'] ?? []) }} ·
                Multi-source issues: {{ count($summary['multi_source']['multi_source_issues'] ?? []) }}
            </p>
            <a href="{{ url('/dashboard/'.filament()->getTenant()?->uuid.'/reputation-source-locations') }}" class="btn btn-sm mt-2">Manage review sources</a>
        </div>
    </div>
</div>
</x-filament-panels::page>
