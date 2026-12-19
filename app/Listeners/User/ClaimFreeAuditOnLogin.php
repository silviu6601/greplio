<?php

namespace App\Listeners\User;

use App\Services\Prospects\FreeAuditClaimService;
use App\Services\Prospects\ProspectIntelligenceException;
use Illuminate\Auth\Events\Login;

class ClaimFreeAuditOnLogin
{
    public function __construct(
        private readonly FreeAuditClaimService $claims,
    ) {}

    /**
     * Finish an interrupted or logged-out connected-audit conversion after the
     * owner signs in. The conversion stays in the session when the claim
     * cannot be completed, so the next dashboard request can retry safely.
     */
    public function handle(Login $event): void
    {
        $conversion = session('free_audit_conversion');

        if (! is_array($conversion) || blank($conversion['connection_uuid'] ?? null)) {
            return;
        }

        if (filled($conversion['tenant_uuid'] ?? null) && filled($conversion['location_id'] ?? null)) {
            return;
        }

        try {
            $this->claims->claim($event->user);
        } catch (ProspectIntelligenceException $exception) {
            session()->flash('free_audit_error', $exception->getMessage());
        }
    }
}
