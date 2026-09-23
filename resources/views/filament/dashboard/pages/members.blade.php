@php use App\Filament\Dashboard\Pages\Members; @endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="text-sm text-gray-700 dark:text-gray-200">
                {{ trans_choice(':count member|:count members', $this->memberCount(), ['count' => $this->memberCount()]) }}
            </p>

            <p class="flex flex-wrap items-center gap-2 text-sm text-gray-500 dark:text-gray-400">
                <span>
                    @if ($this->pendingInvitationCount() > 0)
                        {{ trans_choice(':count invitation pending|:count invitations pending', $this->pendingInvitationCount(), ['count' => $this->pendingInvitationCount()]) }}
                    @elseif ($this->expiredInvitationCount() > 0)
                        {{ trans_choice(':count expired invitation|:count expired invitations', $this->expiredInvitationCount(), ['count' => $this->expiredInvitationCount()]) }}
                    @else
                        {{ __('No invitations pending') }}
                    @endif
                </span>

                <x-filament::button tag="a" :href="Members::invitationsUrl()" color="gray" size="sm">
                    {{ __('View invitations') }}
                </x-filament::button>
            </p>
        </div>

        @if (Members::canManageMembers())
            @livewire('filament.dashboard.users')
        @else
            <x-filament::section>
                <p class="text-sm text-gray-700 dark:text-gray-200">
                    {{ __('A workspace admin manages who can access this workspace, their roles and their location access.') }}
                </p>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
