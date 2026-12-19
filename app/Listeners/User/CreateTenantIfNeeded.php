<?php

namespace App\Listeners\User;

use App\Constants\InvitationStatus;
use App\Models\Invitation;
use App\Services\Prospects\FreeAuditClaimService;
use App\Services\Prospects\ProspectIntelligenceException;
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
        private FreeAuditClaimService $freeAuditClaims,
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

        if (is_array(session('free_audit_conversion')) && filled(session('free_audit_conversion.connection_uuid'))) {
            $tenant = $event->user->tenants()->first();

            if ($tenant !== null) {
                try {
                    $this->freeAuditClaims->claim($event->user, $tenant);
                } catch (ProspectIntelligenceException $exception) {
                    session()->flash('free_audit_error', $exception->getMessage());
                }
            }
        }
    }
}
