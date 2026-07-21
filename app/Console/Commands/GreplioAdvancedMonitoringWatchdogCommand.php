<?php

namespace App\Console\Commands;

use App\Services\Greplio\GoogleReviewPolicySourceService;
use App\Services\Greplio\GreplioDailyMonitoringService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

#[Signature('greplio:advanced-monitoring-watchdog
    {--tenant= : Restrict watchdog to one tenant id}
    {--location= : Restrict watchdog to one location id}
    {--dry-run : Report what would happen without dispatching external API jobs}
    {--force : Bypass cooldown locks}
    {--section=* : Only check specific sections (reviews, profiles, live-checks, policy-cache)}
    {--max-review-age-hours=30 : Hours before review data is considered stale}
    {--max-profile-age-hours=30 : Hours before profile snapshot data is considered stale}
    {--max-live-check-age-hours=30 : Hours before live check data is considered stale}
    {--max-policy-cache-age-hours=168 : Hours before policy cache is considered stale}
    {--cooldown-hours=6 : Minimum hours between catch-up dispatches per section}')]
#[Description('Watchdog that triggers catch-up for stale review, profile, live-check, or policy-cache data.')]
class GreplioAdvancedMonitoringWatchdogCommand extends Command
{
    private const CACHE_KEY_PREFIX = 'greplio.adv_watchdog';

    public function handle(
        GreplioDailyMonitoringService $dailyMonitoringService,
        GoogleReviewPolicySourceService $policyService,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $cooldownHours = max(1, (int) $this->option('cooldown-hours'));
        $tenantId = $this->option('tenant');
        $locationId = $this->option('location');
        $sections = $this->option('section');
        $allSections = empty($sections);

        $maxReviewAgeHours = max(1, (int) $this->option('max-review-age-hours'));
        $maxProfileAgeHours = max(1, (int) $this->option('max-profile-age-hours'));
        $maxLiveCheckAgeHours = max(1, (int) $this->option('max-live-check-age-hours'));
        $maxPolicyCacheAgeHours = max(1, (int) $this->option('max-policy-cache-age-hours'));

        $context = [
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'dry_run' => $dryRun,
            'force' => $force,
            'cooldown_hours' => $cooldownHours,
        ];

        // Check staleness for each section
        $reviewStale = false;
        $profileStale = false;
        $liveCheckStale = false;
        $policyStale = false;

        if ($allSections || in_array('reviews', $sections)) {
            $reviewStale = $this->isReviewDataStale($tenantId, $locationId, $maxReviewAgeHours);
        }

        if ($allSections || in_array('profiles', $sections)) {
            $profileStale = $this->isProfileDataStale($tenantId, $locationId, $maxProfileAgeHours);
        }

        if ($allSections || in_array('live-checks', $sections)) {
            $liveCheckStale = $this->isLiveCheckStale($tenantId, $locationId, $maxLiveCheckAgeHours);
        }

        if ($allSections || in_array('policy-cache', $sections)) {
            $policyStale = $this->isPolicyCacheStale($policyService, $maxPolicyCacheAgeHours);
        }

        $anyStale = $reviewStale || $profileStale || $liveCheckStale || $policyStale;

        $context['review_stale'] = $reviewStale;
        $context['profile_stale'] = $profileStale;
        $context['live_check_stale'] = $liveCheckStale;
        $context['policy_stale'] = $policyStale;

        if (! $anyStale) {
            $this->info('All monitored sections are healthy. No action needed.');
            Log::info('greplio.advanced_monitoring_watchdog.skipped_all_fresh', $context);

            return self::SUCCESS;
        }

        $this->warn('Stale sections detected.');

        if ($dryRun) {
            $this->reportStaleSections($reviewStale, $profileStale, $liveCheckStale, $policyStale, 'DRY RUN');
            Log::info('greplio.advanced_monitoring_watchdog.dry_run', $context);

            return self::SUCCESS;
        }

        $dispatched = false;

        // If both reviews and profiles are stale, one monitor-daily catches both
        if ($reviewStale || $profileStale) {
            $lockKey = self::CACHE_KEY_PREFIX.':monitor_import:'.($tenantId ?? 'all');

            if ($force || ! $this->isInCooldown($lockKey, $cooldownHours)) {
                $this->info('Dispatching catch-up import monitoring...');
                $this->markDispatched($lockKey);
                $counts = $dailyMonitoringService->dispatchDailyMonitoring();

                $context['import_counts'] = $counts;
                $dispatched = true;
                Log::info('greplio.advanced_monitoring_watchdog.dispatched_import', $context);

                $this->info(sprintf(
                    'Catch-up import dispatched: %d review jobs, %d profile jobs for %d locations.',
                    $counts['review_jobs_dispatched'],
                    $counts['profile_jobs_dispatched'],
                    $counts['eligible_locations'],
                ));
            } else {
                $this->warn('Import catch-up skipped: cooldown active. Use --force to override.');
                Log::info('greplio.advanced_monitoring_watchdog.skipped_import_cooldown', $context);
            }
        }

        // Live check catch-up — only if explicitly stale and not covered by monitor-daily
        if ($liveCheckStale && ! $dispatched) {
            $lockKey = self::CACHE_KEY_PREFIX.':live_check:'.($tenantId ?? 'all');

            if ($force || ! $this->isInCooldown($lockKey, $cooldownHours)) {
                $this->info('Live check data is stale. Run greplio:sync-location-seo-data to refresh.');
                $this->markDispatched($lockKey);
                Log::info('greplio.advanced_monitoring_watchdog.live_check_stale_noted', $context);
            }
        }

        // Policy cache catch-up
        if ($policyStale) {
            $lockKey = self::CACHE_KEY_PREFIX.':policy_cache:'.($tenantId ?? 'all');

            if ($force || ! $this->isInCooldown($lockKey, $cooldownHours)) {
                $this->info('Policy cache is stale. Attempting refresh...');

                if ($policyService->refreshEnabled()) {
                    $result = $policyService->refreshOfficialSources(dryRun: $dryRun, force: $force);
                    $context['policy_result'] = $result;
                    Log::info('greplio.advanced_monitoring_watchdog.policy_refreshed', $context);

                    $this->info(sprintf(
                        'Policy refresh: %d refreshed, %d failed. Status: %s.',
                        $result['refreshed'],
                        $result['failed'],
                        $result['source_status'],
                    ));
                } else {
                    $this->warn('Policy refresh not enabled. Using static fallback is acceptable.');
                    Log::info('greplio.advanced_monitoring_watchdog.policy_refresh_disabled', $context);
                }

                $this->markDispatched($lockKey);
            } else {
                $this->warn('Policy cache refresh skipped: cooldown active. Use --force to override.');
                Log::info('greplio.advanced_monitoring_watchdog.skipped_policy_cooldown', $context);
            }
        }

        $this->reportStaleSections($reviewStale, $profileStale, $liveCheckStale, $policyStale, $dispatched ? 'DISPATCHED' : 'SKIPPED');

        return self::SUCCESS;
    }

    private function isReviewDataStale(?string $tenantId, ?string $locationId, int $maxAgeHours): bool
    {
        $threshold = now()->subHours($maxAgeHours);
        $latest = DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('created_at');

        return $latest === null || Carbon::parse($latest)->lt($threshold);
    }

    private function isProfileDataStale(?string $tenantId, ?string $locationId, int $maxAgeHours): bool
    {
        $threshold = now()->subHours($maxAgeHours);
        $latest = DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('created_at');

        return $latest === null || Carbon::parse($latest)->lt($threshold);
    }

    private function isLiveCheckStale(?string $tenantId, ?string $locationId, int $maxAgeHours): bool
    {
        $threshold = now()->subHours($maxAgeHours);
        $latest = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('last_checked_at');

        if ($latest === null) {
            // Also check updated_at as fallback
            $latest = DB::table('location_seo_provider_tasks')
                ->where('provider', 'dataforseo')
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
                ->max('updated_at');
        }

        return $latest === null || Carbon::parse($latest)->lt($threshold);
    }

    private function isPolicyCacheStale(GoogleReviewPolicySourceService $policyService, int $maxAgeHours): bool
    {
        $snapshot = $policyService->snapshot();
        $sourceStatus = $snapshot['policy_source_status'] ?? 'missing';

        if ($sourceStatus === 'live_cached') {
            $lastChecked = $snapshot['policy_last_checked_at'] ?? null;

            return $lastChecked === null || Carbon::parse($lastChecked)->lt(now()->subHours($maxAgeHours));
        }

        // stale_cached or static_fallback → always considered stale for watchdog purposes
        return true;
    }

    private function isInCooldown(string $lockKey, int $cooldownHours): bool
    {
        $lastDispatched = Cache::get($lockKey);

        if ($lastDispatched === null) {
            return false;
        }

        return Carbon::parse($lastDispatched)->diffInHours(now()) < $cooldownHours;
    }

    private function markDispatched(string $lockKey): void
    {
        Cache::put($lockKey, now()->toISOString(), now()->addDays(7));
    }

    private function reportStaleSections(bool $reviewStale, bool $profileStale, bool $liveCheckStale, bool $policyStale, string $action): void
    {
        $this->newLine();
        $this->line(sprintf('[%s] Stale sections:', $action));

        if ($reviewStale) {
            $this->line('  ⚠ Review import data is stale');
        }

        if ($profileStale) {
            $this->line('  ⚠ Profile snapshot data is stale');
        }

        if ($liveCheckStale) {
            $this->line('  ⚠ Live check data is stale');
        }

        if ($policyStale) {
            $this->line('  ⚠ Policy cache is stale');
        }

        if (! $reviewStale && ! $profileStale && ! $liveCheckStale && ! $policyStale) {
            $this->line('  ✓ None');
        }
    }
}
