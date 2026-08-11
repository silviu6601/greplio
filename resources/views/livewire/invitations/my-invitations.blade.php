<div>
    <div class="overflow-x-auto relative">

        @if($invitations->isEmpty() && !$targetedInvitation)
            <div class="text-center p-8">
                <p class="">{{ __('You have no invitations.') }}</p>
            </div>
        @elseif($targetedInvitation && $invitations->isEmpty())
            @if($targetedInvitation->status === 'pending' && $targetedInvitation->expires_at >= now())
                <div class="text-center p-4 mb-4 bg-base-200 rounded">
                    <p class="text-lg font-semibold">{{ __('Invitation from :tenant', ['tenant' => $targetedInvitation->tenant->name]) }}</p>
                    <p class="text-sm opacity-70">
                        {{ __('This invitation was sent to :email.', ['email' => $targetedInvitation->email]) }}
                        @if(auth()->user()->email !== $targetedInvitation->email)
                            {{ __('You are currently logged in as :current. Please log out and register or log in with the invited email to accept.', ['current' => auth()->user()->email]) }}
                        @endif
                    </p>
                    @if(auth()->user()->email === $targetedInvitation->email)
                    <div class="mt-3">
                        <x-button-link.primary wire:click="acceptInvitation('{{ $targetedInvitation->uuid }}')" wire:loading.class="opacity-50 pointer-events-none" wire:target="acceptInvitation('{{ $targetedInvitation->uuid }}')">
                            {{ __('Accept') }}
                        </x-button-link.primary>
                    </div>
                    @endif
                </div>
            @else
                <div class="text-center p-8">
                    <p class="">{{ __('This invitation is no longer available.') }}</p>
                </div>
            @endif
        @elseif($targetedInvitation && !$invitations->contains('uuid', $targetedInvitation->uuid))
            @if($targetedInvitation->status === 'pending' && $targetedInvitation->expires_at >= now())
                <div class="text-center p-4 mb-4 bg-base-200 rounded">
                    <p class="text-lg font-semibold">{{ __('Invitation from :tenant', ['tenant' => $targetedInvitation->tenant->name]) }}</p>
                    <p class="text-sm opacity-70">
                        {{ __('This invitation was sent to :email.', ['email' => $targetedInvitation->email]) }}
                        {{ __('You are logged in as :current. Please log in with the invited email to accept.', ['current' => auth()->user()->email]) }}
                    </p>
                </div>
            @endif
        @else

            @error('invitation')
                <div class="alert alert-error p-2 px-4 text-xs text-white">
                    {{ $message }}
                </div>
            @enderror

            <table class="table">
                <thead>
                    <tr>
                        <th>{{ __('Workspace') }}</th>
                        <th>{{ __('Inviter') }}</th>
                        <th class="text-end">{{ __('Actions') }}</th>
                    </tr>
                </thead>

                <tbody>

                @foreach($invitations as $invitation)
                    <tr @if ($invitation->uuid === ($highlightedUuid ?? null)) class="bg-base-200" @endif>
                        <td>{{ $invitation->tenant->name }}</td>
                        <td>{{ $invitation->user->name }}</td>
                        <td class="text-end flex gap-4 items-end justify-end">
                            <x-button-link.primary wire:click="acceptInvitation('{{ $invitation->uuid }}')" wire:loading.class="opacity-50 pointer-events-none" wire:target="acceptInvitation('{{ $invitation->uuid }}')">
                                {{ __('Accept') }}
                                <div wire:loading wire:target="acceptInvitation('{{ $invitation->uuid }}')">
                                    <span class="loading loading-spinner loading-xs"></span>
                                </div>
                            </x-button-link.primary>
                            <x-button-link.secondary class=" bg-red-200 hover:bg-red-300" wire:click="rejectInvitation('{{ $invitation->uuid }}')">
                                {{ __('Reject') }}
                                <div wire:loading wire:target="rejectInvitation('{{ $invitation->uuid }}')">
                                    <span class="loading loading-spinner loading-xs"></span>
                                </div>
                            </x-button-link.secondary>
                        </td>
                    </tr>

                @endforeach

                </tbody>
            </table>

        @endif
    </div>
</div>
