<?php

namespace App\Console\Commands;

use App\Constants\GreplioGoLiveState;
use App\Models\Tenant;
use App\Services\Greplio\CustomerSuccess\GreplioMonthlyValueReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Step 23A — scheduled executive monthly value review generation.
 *
 * Pure backend work: no page renders, no logins, no provider calls, no AI.
 * Runs after the customer-success job and materializes the previous
 * tenant-local calendar month for every live tenant. Material-fingerprint
 * gated, so a second run with unchanged facts creates no row, no
 * notification and burns no AI call. Demo tenants are produced by the demo
 * seeder, never here.
 */
class GreplioMonthlyValueReviewRunCommand extends Command
{
    protected $signature = 'greplio:monthly-value-review:run
                            {--tenant= : Restrict to one tenant id}
                            {--all-tenants : Run for every live tenant}
                            {--now= : Y-m-d H:i:s override for deterministic runs}
                            {--dry-run : Print what would happen without writing}';

    protected $description = 'Generate the canonical Monthly Greplio Value Review for live tenants';

    public function handle(GreplioMonthlyValueReviewService $reviews): int
    {
        $now = filled($this->option('now'))
            ? CarbonImmutable::parse((string) $this->option('now'))
            : CarbonImmutable::now();
        $dryRun = (bool) $this->option('dry-run');
        $tenantId = filled($this->option('tenant')) ? (int) $this->option('tenant') : null;

        $tenants = Tenant::query()
            ->where('is_demo', false)
            ->when($tenantId !== null, fn ($query) => $query->whereKey($tenantId))
            ->when($tenantId === null && ! $this->option('all-tenants'), fn ($query) => $query->whereKey(0))
            ->when($tenantId === null && $this->option('all-tenants'), fn ($query) => $query->whereIn('go_live_state', [
                GreplioGoLiveState::LIVE,
                GreplioGoLiveState::LIVE_WITH_EXCEPTIONS,
            ]))
            ->orderBy('id')
            ->get();

        $counts = [
            'tenants' => 0,
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'notifications' => 0,
            'ai_calls' => 0,
        ];

        foreach ($tenants as $tenant) {
            $counts['tenants']++;

            if ($dryRun) {
                continue;
            }

            $result = $reviews->generatePreviousMonth($tenant, now: $now);
            match ($result['status']) {
                'created' => $counts['created']++,
                'updated' => $counts['updated']++,
                default => $counts['unchanged']++,
            };
            $counts['notifications'] += (int) ($result['notification_created'] ?? false);
            $counts['ai_calls'] += (int) ($result['ai_calls'] ?? 0);
        }

        $this->info(sprintf(
            'Monthly value reviews processed: %d tenant(s), created %d, updated %d, unchanged %d, %d notification event(s), %d AI call(s).',
            $counts['tenants'],
            $counts['created'],
            $counts['updated'],
            $counts['unchanged'],
            $counts['notifications'],
            $counts['ai_calls'],
        ));

        return self::SUCCESS;
    }
}
