<x-filament-panels::page>
    @php($training = $this->training())
    @php($location = $this->location())
    <div class="space-y-4">
        <div class="flex flex-wrap items-end gap-3">
            <label class="text-sm">
                <span class="mb-1 block text-gray-600 dark:text-gray-300">{{ __('Location') }}</span>
                <select wire:model.live="selectedLocationId" class="fi-select-input rounded-lg border-gray-300 text-sm dark:border-white/10">
                    @foreach ($this->locationOptions() as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <x-filament::button size="sm" wire:click="generate" wire:loading.attr="disabled">{{ $training === null ? __('Create training') : __('Refresh training') }}</x-filament::button>
            @if ($this->qrUrl())
                <x-filament::button size="sm" color="gray" tag="a" :href="$this->qrUrl()" data-greplio-qr-action="{{ $this->hasQrAsset() ? 'open' : 'setup' }}">
                    {{ $this->hasQrAsset() ? __('Open QR asset') : __('Create QR asset') }}
                </x-filament::button>
            @endif
        </div>

        @if ($location === null)
            <p class="text-sm text-gray-500">{{ __('Choose a location to see its training.') }}</p>
        @elseif ($training === null)
            <x-filament::section>
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('No training yet for :location. Create it once — it is stored and only refreshed when your business facts change.', ['location' => $location->name]) }}</p>
            </x-filament::section>
        @elseif ($training->compliance_status !== 'compliant')
            <x-filament::section>
                <p class="text-sm text-amber-700 dark:text-amber-400">{{ __('The generated draft did not pass the review-ask policy check, so it is not shown. Refresh to try again.') }}</p>
            </x-filament::section>
        @else
            @php($content = (array) $training->content)
            <x-filament::section :heading="($content['title'] ?? __('How to ask for reviews')).' · '.$location->name">
                <p class="text-sm text-gray-700 dark:text-gray-200">{{ $content['summary'] ?? '' }}</p>
            </x-filament::section>

            <div class="grid gap-4 lg:grid-cols-2">
                <x-filament::section :heading="__('Best moments to ask')">
                    <ul class="list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-200">
                        @foreach ((array) ($content['best_moments'] ?? []) as $row)
                            <li><strong>{{ $row['moment'] ?? '' }}</strong> — {{ $row['why'] ?? '' }}</li>
                        @endforeach
                    </ul>
                </x-filament::section>

                <x-filament::section :heading="__('What to say')">
                    <ul class="space-y-2 text-sm text-gray-700 dark:text-gray-200">
                        @foreach ((array) ($content['scripts'] ?? []) as $row)
                            <li>
                                <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $row['context'] ?? '' }}</span>
                                <span>{{ $row['script'] ?? '' }}</span>
                            </li>
                        @endforeach
                    </ul>
                </x-filament::section>

                <x-filament::section :heading="__('What not to do')">
                    <ul class="list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-200">
                        @foreach ((array) ($content['avoid'] ?? []) as $row)
                            <li><strong>{{ $row['behavior'] ?? '' }}</strong> — {{ $row['reason'] ?? '' }}</li>
                        @endforeach
                    </ul>
                </x-filament::section>

                <x-filament::section :heading="__('Use your review link')">
                    <p class="text-sm text-gray-700 dark:text-gray-200">{{ $content['qr_tip'] ?? '' }}</p>
                </x-filament::section>

                <x-filament::section :heading="__('60-second practice')">
                    <p class="text-sm text-gray-700 dark:text-gray-200"><strong>{{ $content['practice']['scenario'] ?? '' }}</strong></p>
                    <p class="mt-1 text-sm text-gray-700 dark:text-gray-200">{{ $content['practice']['recommended_response'] ?? '' }}</p>
                </x-filament::section>

                <x-filament::section :heading="__('Keep it policy-safe')">
                    <ul class="list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-200">
                        @foreach (\App\Services\Greplio\ReviewGrowth\ReviewAskPolicyContract::REQUIRED_PROCESS_RULES as $rule)
                            <li>{{ $rule }}</li>
                        @endforeach
                    </ul>
                    <x-filament::button size="sm" class="mt-3" wire:click="markCompleted">{{ __('Mark training complete') }}</x-filament::button>
                </x-filament::section>
            </div>
        @endif
    </div>
</x-filament-panels::page>
