<?php

namespace App\Services\Greplio;

use App\Models\Tenant;
use Illuminate\Support\Collection;

/**
 * Step 3D.1 — Content Manager automation configuration gate.
 *
 * Business code consumes configuration only (never APP_ENV === production
 * checks). Default is conservative: automation is OFF until
 * GREPLIO_CONTENT_MANAGER_AUTOMATION_ENABLED=true. A controlled rollout is
 * possible by listing tenant UUIDs in
 * GREPLIO_CONTENT_MANAGER_AUTOMATION_TENANTS (comma separated); when the
 * allowlist is empty every tenant is eligible under the global gate.
 */
class GoogleContentManagerAutomationGate
{
    public function globallyEnabled(): bool
    {
        return (bool) config('services.greplio.content_manager_automation_enabled', false);
    }

    /**
     * @return array<int, string>
     */
    public function allowlistedTenantUuids(): array
    {
        $raw = (string) config('services.greplio.content_manager_automation_tenants', '');
        if (blank($raw)) {
            return [];
        }

        return collect(explode(',', $raw))
            ->map(fn (string $uuid): string => trim($uuid))
            ->filter(fn (string $uuid): bool => filled($uuid))
            ->values()
            ->all();
    }

    public function isEnabledForTenant(?Tenant $tenant): bool
    {
        if (! $this->globallyEnabled()) {
            return false;
        }

        $allowlist = $this->allowlistedTenantUuids();
        if ($allowlist === []) {
            return true;
        }

        return $tenant !== null && in_array((string) $tenant->uuid, $allowlist, true);
    }

    /**
     * Tenants allowed to run automation (global gate + allowlist), limited
     * to tenants that currently have at least one location to evaluate.
     *
     * @return Collection<int, Tenant>
     */
    public function enabledTenants(): Collection
    {
        if (! $this->globallyEnabled()) {
            return collect();
        }

        $query = Tenant::query()->whereHas('locations');
        $allowlist = $this->allowlistedTenantUuids();
        if ($allowlist !== []) {
            $query->whereIn('uuid', $allowlist);
        }

        return $query->orderBy('id')->get();
    }
}
