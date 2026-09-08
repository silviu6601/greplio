<?php

namespace App\Services\Greplio\Demo;

use App\Exceptions\GreplioDemoWriteBlockedException;
use App\Models\Location;
use App\Models\Tenant;

/**
 * Step 21A — demo write guard.
 *
 * Demo workspaces are persisted with real product models so the real pages
 * can render them, but every potentially external write must be blocked here
 * before it reaches a provider, mailer or SMS gateway.
 */
final class GreplioDemoGuardService
{
    public function isDemoTenant(?Tenant $tenant): bool
    {
        return $tenant !== null && (bool) $tenant->is_demo;
    }

    public function isDemoTenantId(?int $tenantId): bool
    {
        if ($tenantId === null) {
            return false;
        }

        return (bool) Tenant::query()->whereKey($tenantId)->value('is_demo');
    }

    public function isDemoLocation(Location $location): bool
    {
        return (bool) Tenant::query()->whereKey($location->tenant_id)->value('is_demo');
    }

    /**
     * @throws GreplioDemoWriteBlockedException
     */
    public function assertNotDemo(?Tenant $tenant, string $feature = 'action'): void
    {
        if ($this->isDemoTenant($tenant)) {
            throw new GreplioDemoWriteBlockedException($feature);
        }
    }

    /**
     * @throws GreplioDemoWriteBlockedException
     */
    public function assertNotDemoTenantId(?int $tenantId, string $feature = 'action'): void
    {
        if ($this->isDemoTenantId($tenantId)) {
            throw new GreplioDemoWriteBlockedException($feature);
        }
    }

    /**
     * @throws GreplioDemoWriteBlockedException
     */
    public function assertNotDemoLocation(Location $location, string $feature = 'action'): void
    {
        if ($this->isDemoLocation($location)) {
            throw new GreplioDemoWriteBlockedException($feature);
        }
    }
}
