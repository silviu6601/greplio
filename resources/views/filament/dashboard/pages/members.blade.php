@php use App\Filament\Dashboard\Pages\Members; @endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::section
            :heading="__('Members')"
            :description="__('People who can access this workspace, their roles and their location access.')"
        >
            <p class="text-sm text-gray-700 dark:text-gray-200">
                {{ trans_choice(':count member|:count members', $this->memberCount(), ['count' => $this->memberCount()]) }}
            </p>
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Roles, permissions, location access and “receives alerts / tasks / reports” are managed on the members screen.') }}
            </p>
            <div class="mt-3 flex flex-wrap gap-2">
                <x-filament::button tag="a" :href="Members::membersUrl()" color="gray" size="sm">
                    {{ __('Open members') }}
                </x-filament::button>
                @if (Members::canInvite())
                    <x-filament::button tag="a" :href="Members::inviteUrl()" size="sm">
                        {{ __('Invite member') }}
                    </x-filament::button>
                @endif
            </div>
        </x-filament::section>

        <x-filament::section
            :heading="__('Pending invitations')"
            :description="__('Invitations that have not been accepted yet.')"
        >
            <p class="text-sm text-gray-700 dark:text-gray-200">
                {{ trans_choice(':count pending invitation|:count pending invitations', $this->pendingInvitationCount(), ['count' => $this->pendingInvitationCount()]) }}
            </p>
            <div class="mt-3">
                <x-filament::button tag="a" :href="Members::invitationsUrl()" color="gray" size="sm">
                    {{ __('Open invitations') }}
                </x-filament::button>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
