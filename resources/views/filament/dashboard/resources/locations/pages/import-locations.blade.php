<x-filament-panels::page>
    <x-filament::section
        :heading="__('CSV file')"
        :description="__('One row per location. Preview before importing; nothing is created until you import.')"
    >
        <div class="space-y-3">
            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('Columns: name, address, google_place_id, phone, website, timezone, language, external_location_key, manager_email, operations_owner_email. Up to 100 rows per run.') }}
            </p>

            <textarea
                wire:model="csvContent"
                rows="8"
                class="w-full rounded-lg border border-gray-300 bg-white p-3 font-mono text-xs text-gray-950 shadow-sm focus:border-teal-500 focus:ring-teal-500 dark:border-gray-700 dark:bg-gray-900 dark:text-white"
                placeholder="name,address,google_place_id,phone,website,timezone,language,external_location_key,manager_email,operations_owner_email"
            ></textarea>

            <div class="flex flex-wrap gap-2">
                <x-filament::button wire:click="previewImport" color="gray">
                    {{ __('Preview import') }}
                </x-filament::button>
                <x-filament::button wire:click="importLocations">
                    {{ __('Import valid rows') }}
                </x-filament::button>
            </div>
        </div>
    </x-filament::section>

    @if ($importPreview !== null)
        <x-filament::section
            :heading="__('Preview')"
            :description="__('Review what will be created before importing.')"
        >
            <div class="grid gap-2 text-sm sm:grid-cols-2">
                <p>{{ __('Valid rows') }}: <span class="font-semibold">{{ $importPreview['valid'] ?? 0 }}</span></p>
                <p>{{ __('Over plan capacity') }}: <span class="font-semibold">{{ $importPreview['plan_capacity_exceeded'] ?? 0 }}</span></p>
                <p>{{ __('Duplicate') }}: <span class="font-semibold">{{ $importPreview['duplicate'] ?? 0 }}</span></p>
                <p>{{ __('Existing location') }}: <span class="font-semibold">{{ $importPreview['existing_location'] ?? 0 }}</span></p>
                <p>{{ __('Missing required data') }}: <span class="font-semibold">{{ $importPreview['missing_required_data'] ?? 0 }}</span></p>
                <p>{{ __('Invalid timezone') }}: <span class="font-semibold">{{ $importPreview['invalid_timezone'] ?? 0 }}</span></p>
                <p>{{ __('Invalid Google ID') }}: <span class="font-semibold">{{ $importPreview['invalid_google_id'] ?? 0 }}</span></p>
                <p>{{ __('Unknown owner') }}: <span class="font-semibold">{{ $importPreview['unknown_owner'] ?? 0 }}</span></p>
            </div>

            @if (($importPreview['capacity']['unlimited'] ?? false) === false)
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                    {{ __('Location capacity') }}: {{ $importPreview['capacity']['current'] ?? 0 }} / {{ $importPreview['capacity']['max'] ?? 0 }} {{ __('used') }}.
                </p>
            @endif
        </x-filament::section>
    @endif

    @if ($importResult !== null)
        <x-filament::section :heading="__('Imported')">
            <p class="text-sm text-gray-700 dark:text-gray-200">
                {{ __('Locations created') }}: <span class="font-semibold">{{ $importResult['locations_created'] ?? 0 }}</span>
                · {{ __('Owners assigned') }}: <span class="font-semibold">{{ $importResult['owners_assigned'] ?? 0 }}</span>
                · {{ __('Invitations created') }}: <span class="font-semibold">{{ $importResult['invitations_created'] ?? 0 }}</span>
            </p>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Imported locations behave exactly like added locations: each one needs its own Google connection and responsible person.') }}
            </p>
            <div class="mt-3">
                <x-filament::button tag="a" :href="\App\Filament\Dashboard\Resources\Locations\LocationResource::getUrl('index', tenant: \Filament\Facades\Filament::getTenant())" color="gray">
                    {{ __('Back to locations') }}
                </x-filament::button>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
