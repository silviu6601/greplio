<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerAnalysisService;
use App\Services\Greplio\LocalVisibility\LocalVisibilityManagerDecisionService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Step 4B.2 — controlled Local Visibility Manager AI analysis preparation.
 *
 * Requires explicit tenant scope (UUID or numeric id) and is bounded by
 * --limit. Never processes all tenants. Dry-run prints the deterministic
 * decision + evidence fingerprint without any AI call. No recurring
 * scheduler; this command is the only analysis trigger in Step 4B.2.
 */
class GreplioLocalVisibilityPrepareManagerAnalysisCommand extends Command
{
    protected $signature = 'greplio:local-visibility:prepare-manager-analysis
        {--tenant= : Tenant UUID to scope to (required)}
        {--tenant-id= : Numeric tenant id alternative to --tenant}
        {--location-id= : Single location id (optional; default = locations with sufficient data)}
        {--dry-run : Print preflight without any AI call}
        {--limit=5 : Maximum locations to analyze this run}';

    protected $description = 'Prepare bounded Local Visibility Manager AI analysis (Step 4B.2, explicit tenant scope)';

    public function handle(
        LocalVisibilityManagerAnalysisService $analysisService,
        LocalVisibilityManagerDecisionService $decisionService,
    ): int {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $locations = $this->resolveLocations($tenant, $decisionService);
        if ($locations->isEmpty()) {
            $this->line('LOCAL_VISIBILITY_MANAGER_ANALYSIS: NO_ELIGIBLE_LOCATIONS. 0 AI calls.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        foreach ($locations as $location) {
            $result = $analysisService->prepare($tenant, $location, $dryRun);
            $this->line($this->rowLine($result));
        }

        return self::SUCCESS;
    }

    private function resolveTenant(): ?Tenant
    {
        if (filled($this->option('tenant-id'))) {
            return Tenant::query()->find((int) $this->option('tenant-id'));
        }

        if (filled($this->option('tenant'))) {
            return Tenant::query()->where('uuid', (string) $this->option('tenant'))->first();
        }

        return null;
    }

    /**
     * @return Collection<int, Location>
     */
    private function resolveLocations(Tenant $tenant, LocalVisibilityManagerDecisionService $decisionService): Collection
    {
        $query = Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocationStatus::ACTIVE)
            ->orderBy('name');

        if (filled($this->option('location-id'))) {
            $query->where('id', (int) $this->option('location-id'));
        }

        $locations = $query->get();

        return $locations
            ->filter(fn (Location $location): bool => $decisionService->decisionFor($location)['state'] !== LocalVisibilityManagerDecisionService::STATE_INSUFFICIENT_DATA)
            ->take(max(1, (int) $this->option('limit')))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function rowLine(array $row): string
    {
        $status = strtoupper((string) ($row['status'] ?? '?'));
        $location = (string) ($row['location_name'] ?? '');
        $extra = $row['reason'] ?? $row['failure_code'] ?? null;
        $fingerprint = isset($row['decision_fingerprint']) ? ' · FINGERPRINT: '.substr((string) $row['decision_fingerprint'], 0, 12) : '';
        $calls = ' · AI_CALLS: '.($row['ai_calls'] ?? 0);

        return sprintf('[%s] %s%s%s%s', $status, $location, $fingerprint, $calls, $extra !== null ? ' · '.$extra : '');
    }
}
