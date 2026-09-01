<x-filament-panels::page>
    <div>
        <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Logo path') }}</label>
                    <input type="text" wire:model="logoPath" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" placeholder="/storage/agency/logo.png" />
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Accent color') }}</label>
                    <input type="text" wire:model="accentColor" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" placeholder="#0f766e" />
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Report header') }}</label>
                    <input type="text" wire:model="reportHeader" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" />
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Report footer / contact') }}</label>
                    <input type="text" wire:model="reportFooter" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" />
                </div>
                <div>
                    <label class="text-xs font-medium text-gray-600 dark:text-gray-300">{{ __('Contact email') }}</label>
                    <input type="email" wire:model="contactEmail" class="mt-1 w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5" />
                </div>
            </div>
            <div class="mt-3">
                {{ $this->saveBrandingAction }}
            </div>
        </div>
    </div>

    <div class="rounded-xl border border-gray-950/10 bg-white p-4 dark:border-white/10 dark:bg-white/5">
        <h2 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('Custom domain') }}</h2>
        @php($domain = $this->customDomainStatus())
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ __('Status') }}: <span class="font-medium">{{ strtoupper($domain['status']) }}</span></p>
        <p class="mt-1 text-xs text-gray-400">{{ $domain['reason'] }}</p>
        <p class="mt-2 text-xs text-gray-400">{{ __('White-label applies to Greplio customer-facing product and reporting where safe; provider consent and legal identity are never hidden.') }}</p>
    </div>
</x-filament-panels::page>
