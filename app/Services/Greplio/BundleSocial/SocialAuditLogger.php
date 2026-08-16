<?php

namespace App\Services\Greplio\BundleSocial;

use App\Models\SocialAuditEvent;
use App\Models\Tenant;

class SocialAuditLogger
{
    public function record(
        Tenant $tenant,
        string $event,
        ?object $actor = null,
        ?object $target = null,
        array $metadata = [],
    ): SocialAuditEvent {
        return SocialAuditEvent::query()->create([
            'tenant_id' => $tenant->id,
            'actor_type' => $actor ? $actor::class : null,
            'actor_id' => $actor?->getAuthIdentifier(),
            'event' => $event,
            'target_type' => $target ? $target::class : null,
            'target_id' => $target?->getKey(),
            'metadata' => $metadata,
        ]);
    }
}
