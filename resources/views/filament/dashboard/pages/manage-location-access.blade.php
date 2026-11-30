<x-filament-panels::page>
    @php($location = $this->location())

    <div class="greplio-page-stack">
        <x-filament::section>
            <x-slot name="heading">{{ $location->name }}</x-slot>
            <x-slot name="description">{{ __('Assign a manager who can change this location, or a viewer with read-only access.') }}</x-slot>

            <form wire:submit="assignUser" class="greplio-form-stack">
                <div>
                    <label for="location-access-user" class="greplio-field-label">{{ __('Workspace member') }}</label>
                    <x-filament::input.wrapper class="mt-2">
                        <x-filament::input.select id="location-access-user" wire:model="userId">
                            <option value="">{{ __('Choose a person') }}</option>
                            @foreach ($this->users() as $user)
                                <option value="{{ $user->getKey() }}">{{ $user->name }} ({{ $user->email }})</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    @error('userId')
                        <p class="greplio-field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="location-access-level" class="greplio-field-label">{{ __('Location access level') }}</label>
                    <x-filament::input.wrapper class="mt-2">
                        <x-filament::input.select id="location-access-level" wire:model="accessLevel">
                            @foreach ($this->accessLevelOptions() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                    @error('accessLevel')
                        <p class="greplio-field-error">{{ $message }}</p>
                    @enderror
                    <p class="greplio-field-help">
                        {{ __('Managers can connect Google and update this location. Viewers can only see it.') }}
                    </p>
                </div>

                <div class="greplio-form-actions">
                    <x-filament::button tag="a" color="gray" class="min-h-11" :href="$this->dashboardUrl()">
                        {{ __('Back to locations') }}
                    </x-filament::button>
                    <x-filament::button type="submit" icon="heroicon-o-check" class="min-h-11">
                        {{ __('Save access') }}
                    </x-filament::button>
                </div>
            </form>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">{{ __('People with direct access') }}</x-slot>

            @if ($this->assignments()->isEmpty())
                <p class="greplio-supporting">{{ __('No one has direct access yet. Workspace administrators can still manage this location.') }}</p>
            @else
                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($this->assignments() as $member)
                        <li wire:key="location-member-{{ $member->getKey() }}" class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <p class="text-sm font-medium text-gray-900 dark:text-white">{{ $member->name }}</p>
                                <p class="greplio-supporting">{{ $member->email }}</p>
                            </div>
                            <div class="flex flex-wrap items-center gap-3">
                                <x-filament::badge color="gray">
                                    {{ \App\Constants\LocationAccessLevel::tryFrom((string) $member->pivot->access_level)?->label() }}
                                </x-filament::badge>
                                <x-filament::button
                                    wire:click="removeAssignment({{ $member->getKey() }})"
                                    wire:confirm="{{ __('Remove this person’s direct access to :location?', ['location' => $location->name]) }}"
                                    wire:loading.attr="disabled"
                                    wire:target="removeAssignment({{ $member->getKey() }})"
                                    color="danger"
                                    icon="heroicon-o-trash"
                                    class="min-h-11"
                                >
                                    {{ __('Remove access') }}
                                </x-filament::button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
