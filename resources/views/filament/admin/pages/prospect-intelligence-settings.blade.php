<x-filament-panels::page>
    @php($spending = $this->spending())

    <x-filament::section>
        <x-slot name="heading">{{ __('Controlled activation') }}</x-slot>
        <x-slot name="description">{{ __('Changes apply to') }} {{ app()->environment() }}. Production stays fail-closed unless separately configured.</x-slot>

        <form wire:submit="save" class="space-y-5">
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <label class="flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <input wire:model="publicEnabled" type="checkbox" class="h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span class="font-semibold">{{ __('Public analysis enabled') }}</span>
                </label>
                <label class="flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <input wire:model="rightsConfirmed" type="checkbox" class="h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span class="font-semibold">{{ __('Rights confirmed') }}</span>
                </label>
                <label class="flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <input wire:model="aiEnabled" type="checkbox" class="h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span class="font-semibold">{{ __('AI prioritisation enabled') }}</span>
                </label>
                <label class="flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-white/10">
                    <input wire:model="paused" type="checkbox" class="h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span class="font-semibold">{{ __('Pause new scans') }}</span>
                </label>
            </div>

            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                <div><label for="daily-limit" class="greplio-field-label">{{ __('Daily testing budget (USD)') }}</label><input id="daily-limit" wire:model="dailyLimit" type="number" min="0" max="1000" step="0.01" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">@error('dailyLimit')<p class="greplio-field-error">{{ $message }}</p>@enderror</div>
                <div><label for="total-limit" class="greplio-field-label">{{ __('Total testing budget (USD)') }}</label><input id="total-limit" wire:model="totalLimit" type="number" min="0" max="10000" step="0.01" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">@error('totalLimit')<p class="greplio-field-error">{{ $message }}</p>@enderror</div>
                <div><label for="ttl-days" class="greplio-field-label">{{ __('Report expiration (days)') }}</label><input id="ttl-days" wire:model="reportTtlDays" type="number" min="1" max="90" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">@error('reportTtlDays')<p class="greplio-field-error">{{ $message }}</p>@enderror</div>
                <div><label for="retention-days" class="greplio-field-label">{{ __('Provider retention (max 30 days)') }}</label><input id="retention-days" wire:model="retentionDays" type="number" min="1" max="30" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">@error('retentionDays')<p class="greplio-field-error">{{ $message }}</p>@enderror</div>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label for="access-mode" class="greplio-field-label">{{ __('Visitor access') }}</label>
                    <select id="access-mode" wire:model="accessMode" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2">
                        <option value="dev_code">{{ __('Temporary DEV access code') }}</option>
                        <option value="public">{{ __('Public without an account') }}</option>
                    </select>
                </div>
                <div>
                    <label for="access-code" class="greplio-field-label">{{ __('New DEV access code') }}</label>
                    <input id="access-code" wire:model="accessCode" type="password" autocomplete="new-password" class="mt-2 min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2" placeholder="{{ __('Leave blank to keep current') }}">
                    @error('accessCode')<p class="greplio-field-error">{{ $message }}</p>@enderror
                </div>
            </div>

            <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100">
                <p class="font-bold">{{ __('Owner rights review') }}</p>
                <p class="mt-1">{{ __('Enabling public analysis or rights confirmation requires this review. Record the exact sources, uses, exclusions and retention limits actually reviewed.') }}</p>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <div><label for="review-sources" class="greplio-field-label">{{ __('Reviewed sources / terms') }}</label><textarea id="review-sources" wire:model="reviewSources" rows="3" class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2" placeholder="URLs, account terms, date reviewed"></textarea>@error('reviewSources')<p class="greplio-field-error">{{ $message }}</p>@enderror</div>
                <div><label for="covered-uses" class="greplio-field-label">{{ __('Covered uses') }}</label><textarea id="covered-uses" wire:model="coveredUses" rows="3" class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2" placeholder="No-login reports, comparisons, PDF, acquisition"></textarea></div>
                <div><label for="exclusions" class="greplio-field-label">{{ __('Exclusions / unresolved uses') }}</label><textarea id="exclusions" wire:model="exclusions" rows="3" class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2"></textarea></div>
                <div><label for="retention-notes" class="greplio-field-label">{{ __('Retention and attribution notes') }}</label><textarea id="retention-notes" wire:model="retentionNotes" rows="3" class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2"></textarea>@error('retentionNotes')<p class="greplio-field-error">{{ $message }}</p>@enderror</div>
            </div>

            <div><label for="unresolved" class="greplio-field-label">{{ __('Questions still requiring clarification') }}</label><textarea id="unresolved" wire:model="unresolvedQuestions" rows="2" class="mt-2 w-full rounded-lg border border-gray-300 px-3 py-2"></textarea></div>
            <label class="flex items-start gap-3 text-sm"><input wire:model="confirmRightsReview" type="checkbox" class="mt-1 h-4 w-4 rounded border-gray-300 text-primary-600"> <span>{{ __('I recorded the environment-scoped review above. Only enable rights/public access where that review establishes the specific use is permitted.') }}</span></label>
            @error('confirmRightsReview')<p class="greplio-field-error">{{ $message }}</p>@enderror

            <x-filament::button type="submit" size="lg">{{ __('Save controlled configuration') }}</x-filament::button>
        </form>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Actual spending') }}</x-slot>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
            <div class="rounded-xl bg-gray-50 p-3 dark:bg-white/5"><p class="greplio-supporting">{{ __('DataForSEO') }}</p><p class="mt-1 text-xl font-bold">${{ number_format($spending['provider_spent'], 4) }}</p></div>
            <div class="rounded-xl bg-gray-50 p-3 dark:bg-white/5"><p class="greplio-supporting">{{ __('AI') }}</p><p class="mt-1 text-xl font-bold">${{ number_format($spending['ai_spent'], 4) }}</p></div>
            <div class="rounded-xl bg-gray-50 p-3 dark:bg-white/5"><p class="greplio-supporting">{{ __('Reserved') }}</p><p class="mt-1 text-xl font-bold">${{ number_format($spending['reserved'], 4) }}</p></div>
            <div class="rounded-xl bg-gray-50 p-3 dark:bg-white/5"><p class="greplio-supporting">{{ __('Today') }}</p><p class="mt-1 text-xl font-bold">${{ number_format($spending['today'], 4) }}</p></div>
            <div class="rounded-xl bg-gray-50 p-3 dark:bg-white/5"><p class="greplio-supporting">{{ __('Total') }}</p><p class="mt-1 text-xl font-bold">${{ number_format($spending['total'], 4) }}</p></div>
        </div>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Provider requests, last 30 days') }}</x-slot>
        @if (\Illuminate\Support\Facades\Schema::hasTable('provider_purchases'))
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr><th class="py-2">{{ __('Environment') }}</th><th>{{ __('Request') }}</th><th>{{ __('State') }}</th><th>{{ __('Count') }}</th><th>{{ __('Estimated') }}</th><th>{{ __('Actual') }}</th></tr></thead>
                    <tbody>
                        @forelse ($this->purchases() as $purchase)
                            <tr><td class="py-1">{{ $purchase->environment }}</td><td>{{ $purchase->endpoint }}</td><td>{{ $purchase->status }}</td><td>{{ $purchase->requests }}</td><td>${{ number_format((float) $purchase->estimated, 4) }}</td><td>${{ number_format((float) $purchase->actual, 4) }}</td></tr>
                        @empty
                            <tr><td class="py-1" colspan="6">{{ __('No requests recorded.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            <p class="greplio-supporting">{{ __('Available after the purchase record table is created.') }}</p>
        @endif
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">{{ __('Rights reviews and administration history') }}</x-slot>
        <div class="grid gap-5 lg:grid-cols-2">
            <div>
                <h3 class="font-semibold">{{ __('Rights reviews') }}</h3>
                <div class="mt-2 space-y-2">
                    @forelse ($this->rightsReviews() as $review)
                        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                            <p class="font-semibold">{{ $review->decision }} · {{ $review->environment }} · {{ $review->reviewed_at?->toDateTimeString() }}</p>
                            <p class="mt-1">{{ implode(', ', (array) $review->covered_uses) }}</p>
                        </div>
                    @empty
                        <p class="greplio-supporting">{{ __('No rights review recorded.') }}</p>
                    @endforelse
                </div>
            </div>
            <div>
                <h3 class="font-semibold">{{ __('Administration audit') }}</h3>
                <div class="mt-2 space-y-2">
                    @foreach ($this->recentAudits() as $audit)
                        <div class="rounded-lg border border-gray-200 p-3 text-sm dark:border-white/10">
                            <p class="font-semibold">{{ str_replace('_', ' ', $audit->event) }}</p>
                            <p class="greplio-supporting">{{ $audit->environment }} · user {{ $audit->actor_id ?? __('system') }} · {{ $audit->created_at?->toDateTimeString() }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </x-filament::section>
</x-filament-panels::page>
