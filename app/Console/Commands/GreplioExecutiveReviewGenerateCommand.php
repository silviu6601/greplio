<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\Reports\GreplioExecutiveBusinessReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Step 43 — generate the Executive Business Review from persisted canonical
 * truth. 30 days (the closed previous calendar month) is primary; 7 days (the
 * closed previous Monday–Sunday week) is also supported.
 *
 * No provider refresh and no AI call happens here or on any render.
 */
class GreplioExecutiveReviewGenerateCommand extends Command
{
    protected $signature = 'greplio:executive-review:generate
        {--tenant= : Tenant UUID}
        {--tenant-id= : Numeric tenant id alternative}
        {--all-tenants : Process every tenant with at least one active location}
        {--window=both : 30d | 7d | both}
        {--now= : Reference time (ISO-8601)}
        {--force : Repair-regenerate the current closed period (operator only)}
        {--no-notify : Do not create the customer alert (QA / dry-run style)}
        {--dry-run : Compose and print the review without persisting it}';

    protected $description = 'Generate the Step 43 Executive Business Review (deterministic, no AI, no provider)';

    public function handle(GreplioExecutiveBusinessReviewService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $windows = match ((string) $this->option('window')) {
            '30d' => [GreplioExecutiveBusinessReviewService::WINDOW_MONTH],
            '7d' => [GreplioExecutiveBusinessReviewService::WINDOW_WEEK],
            default => GreplioExecutiveBusinessReviewService::WINDOWS,
        };
        $now = filled($this->option('now')) ? CarbonImmutable::parse((string) $this->option('now')) : null;
        $notify = ! (bool) $this->option('no-notify') && ! $dryRun;
        $force = (bool) $this->option('force');

        if ((bool) $this->option('all-tenants')) {
            $this->runForAllTenants($service, $windows, $now, $notify, $force, $dryRun);

            return self::SUCCESS;
        }

        $tenant = $this->resolveTenant();
        if (! $tenant instanceof Tenant) {
            $this->error('Provide --tenant=<uuid> or --tenant-id=<id>. Refusing to run without explicit tenant scope.');

            return self::FAILURE;
        }

        foreach ($windows as $window) {
            $this->generateFor($service, $tenant, $window, $now, $notify, $force, $dryRun, verbose: true);
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $windows
     */
    private function runForAllTenants(
        GreplioExecutiveBusinessReviewService $service,
        array $windows,
        ?CarbonImmutable $now,
        bool $notify,
        bool $force,
        bool $dryRun,
    ): void {
        $processed = 0;
        $skipped = 0;
        $failed = 0;

        Tenant::query()
            ->orderBy('id')
            ->chunkById(50, function ($tenants) use ($service, $windows, $now, $notify, $force, $dryRun, &$processed, &$skipped, &$failed): void {
                foreach ($tenants as $tenant) {
                    if (! $tenant instanceof Tenant) {
                        continue;
                    }

                    if (! $this->hasActiveLocation($tenant)) {
                        $skipped++;

                        continue;
                    }

                    try {
                        foreach ($windows as $window) {
                            $this->generateFor($service, $tenant, $window, $now, $notify, $force, $dryRun);
                        }
                        $processed++;
                    } catch (Throwable $exception) {
                        $failed++;
                        $this->warn(sprintf('tenant=%s failed (%s)', $tenant->uuid, $exception::class));
                    }
                }
            });

        $this->line(sprintf('EXECUTIVE_REVIEW tenants_processed=%d tenants_skipped=%d tenants_failed=%d dry_run=%s', $processed, $skipped, $failed, $dryRun ? 'yes' : 'no'));
    }

    private function generateFor(
        GreplioExecutiveBusinessReviewService $service,
        Tenant $tenant,
        string $window,
        ?CarbonImmutable $now,
        bool $notify,
        bool $force,
        bool $dryRun,
        bool $verbose = false,
    ): void {
        if ($dryRun) {
            $period = $service->periodFor($tenant, $window, $now);
            $facts = $service->factsFor(
                $tenant,
                null,
                Location::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('status', LocationStatus::ACTIVE)
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all(),
                $period,
                $window,
                $now ?? CarbonImmutable::now(),
            );

            $this->line(sprintf(
                'tenant=%s window=%s period=%s..%s DRY-RUN summary_lines=%d changes=%d handled=%d needs_you=%d ready=%d locations=%d focus=%d',
                $tenant->uuid,
                $window,
                $facts['period']['start'],
                $facts['period']['end'],
                count($facts['executive_summary']),
                count($facts['what_changed']),
                (int) ($facts['greplio_handled']['total'] ?? 0),
                count($facts['needs_you']),
                count($facts['ready_for_you']),
                count($facts['location_comparison']),
                count($facts['focus_next']),
            ));

            return;
        }

        $result = $service->generate($tenant, $window, null, $now, $force, $notify);
        $review = $result['review'];

        $this->line(sprintf(
            'tenant=%s window=%s status=%s report_id=%s period=%s..%s handled=%d needs_you=%d ready=%d notification=%s',
            $tenant->uuid,
            $window,
            $result['status'],
            $review?->id !== null ? (string) $review->id : 'n/a',
            $review !== null ? CarbonImmutable::instance($review->period_start)->toDateString() : '',
            $review !== null ? CarbonImmutable::instance($review->period_end)->toDateString() : '',
            (int) ($result['facts']['greplio_handled']['total'] ?? 0),
            count($result['facts']['needs_you'] ?? []),
            count($result['facts']['ready_for_you'] ?? []),
            $result['notification_created'] ? 'yes' : 'no',
        ));

        if ($verbose) {
            foreach (($result['facts']['executive_summary'] ?? []) as $line) {
                $this->line('  • '.$line);
            }
        }
    }

    private function hasActiveLocation(Tenant $tenant): bool
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocationStatus::ACTIVE)
            ->exists();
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
