<?php

namespace App\Console\Commands;

use App\Services\Greplio\GreplioDailyMonitoringService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

#[Signature('greplio:monitoring-watchdog
    {--tenant= : Restrict watchdog check to one tenant id}
    {--dry-run : Report what would happen without dispatching}
    {--max-age-hours=30 : Hours before data is considered stale}
    {--cooldown-hours=6 : Minimum hours between catch-up dispatches}
    {--force : Bypass cooldown lock}')]
#[Description('Watchdog that triggers catch-up monitoring when Greplio import data becomes stale.')]
class GreplioMonitoringWatchdogCommand extends Command
{
    private const CACHE_KEY_PREFIX = 'greplio.monitoring_watchdog.last_dispatched';

    /**
     * Execute the console command.
     */
    public function handle(GreplioDailyMonitoringService $dailyMonitoringService): int
    {
        $maxAgeHours = max(1, (int) $this->option('max-age-hours'));
        $cooldownHours = max(1, (int) $this->option('cooldown-hours'));
        $tenantId = $this->option('tenant');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        $staleCheck = $this->checkStaleness($tenantId, $maxAgeHours);

        $context = [
            'tenant_id' => $tenantId,
            'max_age_hours' => $maxAgeHours,
            'cooldown_hours' => $cooldownHours,
            'dry_run' => $dryRun,
            'force' => $force,
            'latest_review_at' => $staleCheck['latest_review_at'],
            'latest_profile_at' => $staleCheck['latest_profile_at'],
            'review_stale' => $staleCheck['review_stale'],
            'profile_stale' => $staleCheck['profile_stale'],
        ];

        if (! $staleCheck['any_stale']) {
            $this->info('Greplio monitoring data is fresh. No action needed.');
            Log::info('greplio.monitoring_watchdog.skipped_fresh', $context);

            return self::SUCCESS;
        }

        $this->warn(sprintf(
            'Greplio monitoring data is stale. Latest review: %s, Latest profile: %s.',
            $staleCheck['latest_review_at'] ?? 'never',
            $staleCheck['latest_profile_at'] ?? 'never',
        ));

        if ($dryRun) {
            $this->line('[DRY RUN] Would dispatch catch-up monitoring via greplio:monitor-daily.');
            Log::info('greplio.monitoring_watchdog.dry_run_stale', $context);

            return self::SUCCESS;
        }

        if (! $force && $this->isInCooldown($cooldownHours)) {
            $lastDispatched = $this->lastDispatchedAt();
            $this->warn(sprintf(
                'Cooldown active: last catch-up dispatch was at %s (%s). Use --force to override.',
                $lastDispatched,
                Carbon::parse($lastDispatched)->diffForHumans(),
            ));
            $context['cooldown_active'] = true;
            $context['last_dispatched_at'] = $lastDispatched;
            Log::info('greplio.monitoring_watchdog.skipped_cooldown', $context);

            return self::SUCCESS;
        }

        $this->info('Dispatching catch-up monitoring via greplio:monitor-daily...');
        $this->markDispatched();

        $counts = $dailyMonitoringService->dispatchDailyMonitoring();

        $context['dispatch_counts'] = $counts;
        Log::info('greplio.monitoring_watchdog.dispatched', $context);

        $this->info(sprintf(
            'Catch-up dispatched: %d review jobs, %d profile jobs for %d eligible locations.',
            $counts['review_jobs_dispatched'],
            $counts['profile_jobs_dispatched'],
            $counts['eligible_locations'],
        ));

        return self::SUCCESS;
    }

    /**
     * @return array{any_stale: bool, review_stale: bool, profile_stale: bool, latest_review_at: ?string, latest_profile_at: ?string}
     */
    private function checkStaleness(?string $tenantId, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);

        $latestReviewAt = DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->max('created_at');

        $latestProfileAt = DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->max('created_at');

        $reviewStale = $latestReviewAt === null || Carbon::parse($latestReviewAt)->lt($threshold);
        $profileStale = $latestProfileAt === null || Carbon::parse($latestProfileAt)->lt($threshold);

        return [
            'any_stale' => $reviewStale || $profileStale,
            'review_stale' => $reviewStale,
            'profile_stale' => $profileStale,
            'latest_review_at' => $latestReviewAt,
            'latest_profile_at' => $latestProfileAt,
        ];
    }

    private function cacheKey(): string
    {
        return self::CACHE_KEY_PREFIX;
    }

    private function isInCooldown(int $cooldownHours): bool
    {
        $lastDispatched = $this->lastDispatchedAt();

        if ($lastDispatched === null) {
            return false;
        }

        return Carbon::parse($lastDispatched)->diffInHours(now()) < $cooldownHours;
    }

    private function lastDispatchedAt(): ?string
    {
        return Cache::get($this->cacheKey());
    }

    private function markDispatched(): void
    {
        Cache::put($this->cacheKey(), now()->toISOString(), now()->addDays(7));
    }
}
