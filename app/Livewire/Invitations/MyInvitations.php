<?php

namespace App\Livewire\Invitations;

use App\Models\Invitation;
use App\Services\TenantService;
use App\Services\UserDashboardService;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class MyInvitations extends Component
{
    public ?string $invitationUuid = null;

    public function mount(?string $invitationUuid = null): void
    {
        $this->invitationUuid = $invitationUuid;
    }

    public function render(TenantService $tenantService): View
    {
        $targetedInvitation = null;
        if ($this->invitationUuid !== null) {
            $targetedInvitation = Invitation::where('uuid', $this->invitationUuid)
                ->with('tenant', 'user')
                ->first();
        }

        return view('livewire.invitations.my-invitations', [
            'invitations' => $tenantService->getUserInvitations(auth()->user()),
            'highlightedUuid' => $this->invitationUuid,
            'targetedInvitation' => $targetedInvitation,
        ]);
    }

    public function acceptInvitation(string $invitationUuid, TenantService $tenantService, UserDashboardService $userDashboardService)
    {
        $invitation = Invitation::where('uuid', $invitationUuid)->firstOrFail();
        $result = $tenantService->acceptInvitation($invitation, auth()->user());

        if ($result === false) {
            throw ValidationException::withMessages([
                'invitation' => __('You cannot accept this invitation, please contact support.'),
            ]);
        }

        return redirect($userDashboardService->getUserDashboardUrl(auth()->user()));
    }

    public function rejectInvitation(string $invitationUuid, TenantService $tenantService)
    {
        $invitation = Invitation::where('uuid', $invitationUuid)->firstOrFail();
        $tenantService->rejectInvitation($invitation, auth()->user());
    }
}
