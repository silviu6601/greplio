<x-filament-panels::page>
    @php($usage = $this->usage())
    @foreach ($this->providers() as $key => $provider)
        <x-filament::section>
            <x-slot name="heading">{{ ucfirst($key) }}</x-slot>
            <x-slot name="description">{{ $provider['configured'] ? __('Authentication configured') : __('Authentication missing') }} · {{ $key === \App\Services\AiBrain\AiProviderPolicy::PROVIDER ? __('Standard for all text AI') : __('Reserved for future Google post images; no text operation may use it without the owner’s approval') }}</x-slot>
            <p class="greplio-supporting">
                {{ __('Last connection test') }}: {{ $provider['test'] ? $provider['test']['at'].' · '.($provider['test']['ok'] ? __('passed') : __('failed').' ('.$provider['test']['status'].')') : __('never') }}<br>
                {{ __('Last successful execution') }}: {{ $provider['last_success'] ?? __('never') }}<br>
                {{ __('Last failure') }}: {{ $provider['last_failure'] ? $provider['last_failure']->created_at.' · '.$provider['last_failure']->error_category : __('none') }}
            </p>
            <x-filament::button size="sm" color="gray" class="mt-3" wire:click="testProvider('{{ $key }}')">{{ __('Test connection (free)') }}</x-filament::button>
            <ul class="mt-4 divide-y divide-gray-200 text-sm dark:divide-white/10">
                @foreach ($provider['models'] as $model => $details)
                    @php($price = config("services.ai_brain.providers.{$key}.model_pricing")[$model] ?? null)
                    <li class="py-3">
                        <p class="break-words"><span class="font-semibold">{{ $details['name'] }}</span> · {{ $model }}</p>
                        <p class="greplio-supporting">
                            {{ __('Supports') }}: {{ implode(', ', $details['supports']) }} ·
                            {{ __('Context / output') }}: {{ $details['context'] ? number_format($details['context']).' / '.number_format($details['max_output']) : __('not verified') }} ·
                            {{ __('Availability') }}: {{ $provider['test'] === null ? __('not tested') : (in_array($model, $provider['test']['reachable_models'], true) ? __('reachable') : __('not reachable')) }} ·
                            {{ $details['verified_at'] ? __('Details verified').' '.$details['verified_at'] : __('Details not verified') }}<br>
                            {{ $price ? __('Peak price per million: input $:in, output $:out', ['in' => $price['input_cache_miss_per_1m']['peak'], 'out' => $price['output_per_1m']['peak']]) : __('Price: provider-level estimate, $:in / $:out per million', ['in' => config("services.ai_brain.providers.{$key}.input_price_per_1m"), 'out' => config("services.ai_brain.providers.{$key}.output_price_per_1m")]) }}<br>
                            {{ __('Used by') }}: {{ implode(', ', $usage["{$key} / {$model}"] ?? []) ?: __('no task') }}
                        </p>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
