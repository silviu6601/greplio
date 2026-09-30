<?php

namespace App\Services\Greplio\Operations;

use App\Exceptions\GreplioExternalWriteBlockedException;
use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\SocialAuditLogger;
use Illuminate\Support\Facades\Log;

/**
 * Step 24A — canonical pilot write gate.
 *
 * One operator-level kill switch for every real external write/send during a
 * production pilot. It is default-safe (closed) and is checked at each
 * canonical write boundary, plus a tenant-agnostic check inside the provider
 * transport clients so a secondary service path cannot bypass the global
 * lock. It is not demo-specific and it does not replace the existing
 * approval/autonomy/per-tenant controls: those still apply on top.
 *
 * Configuration (see config/services.php):
 * - services.greplio.external_writes.enabled: global lock (default false)
 * - services.greplio.external_writes.tenant_allowlist: optional tenant UUIDs/ids
 *   that are permitted once the global gate is enabled
 * - services.greplio.external_writes.paused_tenants: tenant UUIDs/ids that are
 *   always blocked, even when the global gate is enabled
 */
final class GreplioExternalWriteGate
{
    public const WORKFLOW_GOOGLE_POST = 'google_post_publish';

    public const WORKFLOW_REVIEW_REPLY = 'review_reply_publish';

    public const WORKFLOW_REVIEW_REQUEST = 'review_request_send';

    /** Greplio corporate marketing publication through bundle.social. */
    public const WORKFLOW_MARKETING_POST = 'marketing_post_publish';

    public function __construct(
        private readonly SocialAuditLogger $auditLogger,
    ) {}

    public function globallyEnabled(): bool
    {
        return (bool) config('services.greplio.external_writes.enabled', false);
    }

    public function isTenantAllowed(?int $tenantId): bool
    {
        $allowlist = $this->configuredTenants('tenant_allowlist');

        if ($allowlist === []) {
            return true;
        }

        if ($tenantId === null) {
            return false;
        }

        return in_array((string) $tenantId, $allowlist, true)
            || in_array($this->tenantUuid($tenantId), $allowlist, true);
    }

    public function isTenantPaused(?int $tenantId): bool
    {
        if ($tenantId === null) {
            return false;
        }

        $paused = $this->configuredTenants('paused_tenants');

        return in_array((string) $tenantId, $paused, true)
            || in_array($this->tenantUuid($tenantId), $paused, true);
    }

    public function isOpenForTenant(?int $tenantId): bool
    {
        return $this->globallyEnabled()
            && ! $this->isTenantPaused($tenantId)
            && $this->isTenantAllowed($tenantId);
    }

    /**
     * @return array{enabled: bool, tenant_id: ?int, tenant_allowed: bool, tenant_paused: bool, open: bool, reason: string}
     */
    public function status(?int $tenantId = null): array
    {
        $enabled = $this->globallyEnabled();
        $paused = $this->isTenantPaused($tenantId);
        $allowed = $this->isTenantAllowed($tenantId);
        $open = $enabled && ! $paused && $allowed;

        return [
            'enabled' => $enabled,
            'tenant_id' => $tenantId,
            'tenant_allowed' => $allowed,
            'tenant_paused' => $paused,
            'open' => $open,
            'reason' => match (true) {
                ! $enabled => 'Global pilot write gate is closed.',
                $paused => 'This tenant is paused for external writes.',
                ! $allowed => 'This tenant is not on the external-write allowlist.',
                default => 'External writes are open for this tenant.',
            },
        ];
    }

    /**
     * @throws GreplioExternalWriteBlockedException
     */
    public function assertOpen(?int $tenantId, string $workflow, ?object $target = null): void
    {
        $status = $this->status($tenantId);

        if ($status['open']) {
            return;
        }

        $this->recordBlocked($tenantId, $workflow, $status['reason'], $target);

        throw new GreplioExternalWriteBlockedException($workflow, $status['reason']);
    }

    /**
     * Tenant-agnostic guard used inside provider transport clients so that no
     * secondary service path can bypass the global kill switch.
     *
     * @throws GreplioExternalWriteBlockedException
     */
    public function assertGloballyEnabled(string $workflow, ?object $target = null): void
    {
        if ($this->globallyEnabled()) {
            return;
        }

        $reason = 'Global pilot write gate is closed.';
        $this->recordBlocked(null, $workflow, $reason, $target);

        throw new GreplioExternalWriteBlockedException($workflow, $reason);
    }

    /**
     * @return array<int, string>
     */
    private function configuredTenants(string $key): array
    {
        $value = config('services.greplio.external_writes.'.$key, []);

        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($item): string => trim((string) $item),
            $value,
        ), static fn (string $item): bool => $item !== ''));
    }

    private function tenantUuid(?int $tenantId): string
    {
        if ($tenantId === null) {
            return '';
        }

        return (string) Tenant::query()->whereKey($tenantId)->value('uuid');
    }

    private function recordBlocked(?int $tenantId, string $workflow, string $reason, ?object $target): void
    {
        Log::warning('greplio.external_write.blocked', [
            'tenant_id' => $tenantId,
            'workflow' => $workflow,
            'reason' => $reason,
        ]);

        if ($tenantId === null) {
            return;
        }

        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            return;
        }

        $this->auditLogger->record($tenant, 'external_write_blocked', null, $target, [
            'workflow' => $workflow,
            'reason' => $reason,
        ]);
    }
}
