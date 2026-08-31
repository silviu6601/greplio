<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Greplio\GreplioNextBestActionExplanationService;
use App\Services\Greplio\GreplioNextBestActionService;
use Illuminate\Console\Command;

/**
 * Step 5B — controlled Next Best Action executive explanation preparation.
 *
 * Requires explicit tenant scope. --dry-run prints the deterministic winner
 * + evidence fingerprint without any AI call. Step 5B stays controlled/
 * manual (no broad background AI automation).
 */
class GreplioManagerPrepareNextBestActionExplanationCommand extends Command
{
    protected $signature = 'greplio:manager:prepare-next-best-action-explanation
        {--tenant= : Tenant UUID to scope to (required)}
        {--tenant-id= : Numeric tenant id alternative to --tenant}
        {--dry-run : Print preflight without any AI call}';

    protected $description = 'Prepare the bounded executive explanation for the deterministic Next Best Action (Step 5B)';

    public function handle(
        GreplioNextBestActionExplanationService $explanation,
        GreplioNextBestActionService $nba,
    ): int {
        $tenant = $this->resolveTenant();
        if ($tenant === null) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        $user = $tenant->users()->first();
        if ($user === null) {
            $this->error('Tenant has no users to scope the explanation to.');

            return self::FAILURE;
        }

        if ((bool) $this->option('dry-run')) {
            $decision = $nba->determineFor($tenant, $user);
            $this->line('NBA_WINNER: '.json_encode($decision['winner'] ?? null, JSON_UNESCAPED_UNICODE));
            $this->line('RUNNER_UP: '.json_encode($decision['runner_up'] ?? null, JSON_UNESCAPED_UNICODE));
            $this->line('WHY: '.($decision['why_winner_beat_runner_up'] ?? 'n/a'));
        }

        $result = $explanation->prepare($tenant, $user, (bool) $this->option('dry-run'));
        $this->line(sprintf(
            '[%s] tenant %d · AI_CALLS: %d%s',
            strtoupper((string) $result['status']),
            (int) $tenant->id,
            (int) ($result['ai_calls'] ?? 0),
            isset($result['decision_fingerprint']) ? ' · FINGERPRINT: '.substr((string) $result['decision_fingerprint'], 0, 12) : '',
        ));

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
}
