<?php

namespace App\Listeners\User;

use App\Constants\InvitationStatus;
use App\Models\Invitation;
use App\Services\SessionService;
use App\Services\TenantCreationService;
use Illuminate\Auth\Events\Registered;

class CreateTenantIfNeeded
{
    /**
     * Create the event listener.
     */
    public function __construct(
        private SessionService $sessionService,
        private TenantCreationService $tenantCreationService,
    ) {}

    /**
     * Handle the event.
     */
    public function handle(Registered $event): void
    {
        $hasPendingInvitation = Invitation::query()
            ->where('email', $event->user->email)
            ->where('status', InvitationStatus::PENDING->value)
            ->where('expires_at', '>=', now())
            ->exists();

        if ($hasPendingInvitation) {
            return;
        }

        if ($this->sessionService->shouldCreateTenantForFreePlanUser() ||
            config('app.create_tenant_on_user_registration', false)
        ) {
            $this->tenantCreationService->createTenantForFreePlanUser($event->user);
            $this->sessionService->resetCreateTenantForFreePlanUser();
        }
    }
}
