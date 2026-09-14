<x-filament-panels::page>
<div class="space-y-6">
    <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <p class="text-sm text-gray-600 dark:text-gray-300">
            Autonomy lets you decide how much routine work Greplio may handle without asking.
            Observation and safe preparation always continue. External sends, publications, and profile changes
            follow the choices below — and compliance rules (consent, suppression, cooldown, quiet hours, review gating)
            are never bypassed by any setting here.
        </p>
        <label class="mt-3 flex items-center gap-2 text-sm font-medium text-gray-900 dark:text-white">
            <input type="checkbox" wire:model="paused" class="rounded border-gray-300">
            Pause all automatic external execution (safe internal observation continues)
        </label>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Review growth</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Campaign preparation is automatic. Choose what happens before a campaign sends to eligible customers.</p>
            <div class="mt-3 space-y-2 text-sm">
                <label class="flex items-center gap-2"><input type="radio" wire:model="reviewGrowthMode" value="approval_required" class="accent-primary-600"><span>Ask before every campaign send</span></label>
                <label class="flex items-center gap-2"><input type="radio" wire:model="reviewGrowthMode" value="auto_execute_with_limits" class="accent-primary-600"><span>Send automatically within my limits</span></label>
            </div>
            <div class="mt-4 grid grid-cols-2 gap-3">
                <label class="text-xs text-gray-500 dark:text-gray-400">Daily review requests
                    <input type="number" min="1" wire:model="dailyReviewRequests" class="mt-1 w-full rounded border-gray-300 text-sm">
                </label>
                <label class="text-xs text-gray-500 dark:text-gray-400">Weekly review requests
                    <input type="number" min="1" wire:model="weeklyReviewRequests" class="mt-1 w-full rounded border-gray-300 text-sm">
                </label>
            </div>
        </div>

        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Google posts</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Content preparation is automatic. Choose what happens before a validated post is published.</p>
            <div class="mt-3 space-y-2 text-sm">
                <label class="flex items-center gap-2"><input type="radio" wire:model="googlePostMode" value="approval_required" class="accent-primary-600"><span>Always ask me before publishing</span></label>
                <label class="flex items-center gap-2"><input type="radio" wire:model="googlePostMode" value="auto_execute_with_limits" class="accent-primary-600"><span>Publish automatically after Greplio prepares and validates the post</span></label>
            </div>
            <label class="mt-4 block text-xs text-gray-500 dark:text-gray-400">Weekly Google posts
                <input type="number" min="1" wire:model="weeklyGooglePosts" class="mt-1 w-full rounded border-gray-300 text-sm">
            </label>
        </div>

        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Review replies</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Greplio prepares reply drafts automatically. Publication always requires your approval in V1.</p>
            <p class="mt-2 rounded bg-gray-50 px-3 py-2 text-sm font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">☑ Always require my approval</p>
        </div>

        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Profile changes</h2>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Categories, description, hours, services, address, and phone are never changed automatically.</p>
            <p class="mt-2 rounded bg-gray-50 px-3 py-2 text-sm font-medium text-gray-700 dark:bg-white/5 dark:text-gray-300">☑ Always require my approval</p>
        </div>
    </div>

    <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <div class="flex items-center justify-between">
            <div>
                <h2 class="text-sm font-semibold text-gray-950 dark:text-white">Location overrides</h2>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">Optional per-location choices override the workspace defaults above.</p>
            </div>
            <button type="button" wire:click="addLocationOverride" class="btn btn-sm">Add location</button>
        </div>
        @forelse ($locationOverrides as $index => $override)
            <div class="mt-3 grid gap-3 rounded-lg bg-gray-50 p-3 sm:grid-cols-3 dark:bg-white/5">
                <select wire:model="locationOverrides.{{ $index }}.location_id" class="rounded border-gray-300 text-sm">
                    <option value="">Choose location</option>
                    @foreach ($this->locationOptions() as $locationId => $locationName)
                        <option value="{{ $locationId }}">{{ $locationName }}</option>
                    @endforeach
                </select>
                <select wire:model="locationOverrides.{{ $index }}.review_growth_mode" class="rounded border-gray-300 text-sm">
                    <option value="approval_required">Review growth: ask first</option>
                    <option value="auto_execute_with_limits">Review growth: auto within limits</option>
                </select>
                <select wire:model="locationOverrides.{{ $index }}.google_post_mode" class="rounded border-gray-300 text-sm">
                    <option value="approval_required">Google posts: ask first</option>
                    <option value="auto_execute_with_limits">Google posts: auto after validation</option>
                </select>
            </div>
        @empty
            <p class="mt-3 text-sm text-gray-400">No location overrides — workspace defaults apply everywhere.</p>
        @endforelse
    </div>

    @if (in_array($reviewGrowthMode, ['auto_execute_with_limits'], true) || in_array($googlePostMode, ['auto_execute_with_limits'], true))
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 dark:border-amber-500/30 dark:bg-amber-500/10">
            <p class="text-sm font-medium text-amber-800 dark:text-amber-200">You are enabling automatic external execution.</p>
            <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">
                Greplio may send review requests and publish validated Google posts automatically, within the limits above and
                with every action recorded in your Trust &amp; Activity history. You can pause this at any time. Consent,
                suppression, cooldown, quiet hours, and review-gating rules still always apply.
            </p>
            <label class="mt-2 flex items-center gap-2 text-sm font-medium text-amber-800 dark:text-amber-200">
                <input type="checkbox" wire:model="confirmedExternalAutonomy" class="rounded border-amber-400">
                I understand and confirm this choice for the locations above
            </label>
        </div>
    @endif

    <div>
        <button type="button" wire:click="save" class="btn btn-primary">Save autonomy settings</button>
    </div>
</div>
</x-filament-panels::page>
