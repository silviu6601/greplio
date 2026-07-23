<?php

namespace App\Console\Commands;

use App\Constants\LocationStatus;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\GoogleReviewPolicySourceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

#[Signature('greplio:advanced-monitoring-health
    {--tenant= : Restrict report to one tenant id}
    {--location= : Restrict report to one location id}
    {--json : Output as JSON}
    {--max-review-age-hours=30 : Hours before review data is considered stale}
    {--max-profile-age-hours=30 : Hours before profile snapshot data is considered stale}
    {--max-live-check-age-hours=30 : Hours before live check data is considered stale}
    {--max-policy-cache-age-hours=168 : Hours before policy cache is considered stale (default 7 days)}')]
#[Description('Read-only unified health check covering reviews, profiles, live checks, policy cache, and queues.')]
class GreplioAdvancedMonitoringHealthCommand extends Command
{
    public function handle(GoogleReviewPolicySourceService $policyService): int
    {
        $maxReviewAgeHours = max(1, (int) $this->option('max-review-age-hours'));
        $maxProfileAgeHours = max(1, (int) $this->option('max-profile-age-hours'));
        $maxLiveCheckAgeHours = max(1, (int) $this->option('max-live-check-age-hours'));
        $maxPolicyCacheAgeHours = max(1, (int) $this->option('max-policy-cache-age-hours'));
        $tenantId = $this->option('tenant');
        $locationId = $this->option('location');

        $report = $this->buildReport(
            $tenantId,
            $locationId,
            $maxReviewAgeHours,
            $maxProfileAgeHours,
            $maxLiveCheckAgeHours,
            $maxPolicyCacheAgeHours,
            $policyService,
        );

        Log::info('greplio.advanced_monitoring_health.checked', array_merge(
            ['tenant_id' => $tenantId, 'location_id' => $locationId],
            $report,
        ));

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $this->anyStaleOrWarning($report) ? self::FAILURE : self::SUCCESS;
        }

        $this->renderReport($report);

        return $this->anyStaleOrWarning($report) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReport(
        ?string $tenantId,
        ?string $locationId,
        int $maxReviewAgeHours,
        int $maxProfileAgeHours,
        int $maxLiveCheckAgeHours,
        int $maxPolicyCacheAgeHours,
        GoogleReviewPolicySourceService $policyService,
    ): array {
        return [
            'database' => DB::connection()->getDatabaseName(),
            'tenants_count' => DB::table('tenants')->count(),
            'monitored_locations_count' => $this->monitoredLocationsCount($tenantId),
            'review_import_health' => $this->reviewImportHealth($tenantId, $locationId, $maxReviewAgeHours),
            'profile_data_health' => $this->profileDataHealth($tenantId, $locationId, $maxProfileAgeHours),
            'live_check_health' => $this->liveCheckHealth($tenantId, $locationId, $maxLiveCheckAgeHours),
            'policy_cache_health' => $this->policyCacheHealth($policyService, $maxPolicyCacheAgeHours),
            'queue_health' => $this->queueHealth(),
            'provider_warnings' => $this->providerWarnings($tenantId),
            'ai_fallback_health' => $this->aiFallbackHealth($tenantId),
            'cron_recommendation' => $this->cronRecommendation(),
            'checked_at' => now()->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewImportHealth(?string $tenantId, ?string $locationId, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);

        $latestReviewAt = DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('created_at');

        $latestSyncFinishedAt = DB::table('review_sync_runs')
            ->where('status', 'completed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('finished_at');

        $recentFailures = DB::table('review_sync_runs')
            ->where('status', 'failed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->where('finished_at', '>=', now()->subDays(7))
            ->count();

        $reviewsLast24h = DB::table('reviews')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $stale = $latestReviewAt === null || Carbon::parse($latestReviewAt)->lt($threshold);

        return [
            'latest_review_imported_at' => $latestReviewAt,
            'latest_sync_finished_at' => $latestSyncFinishedAt,
            'recent_failures_7d' => $recentFailures,
            'reviews_imported_last_24h' => $reviewsLast24h,
            'max_age_hours' => $maxAgeHours,
            'stale' => $stale,
            'status' => $stale ? 'stale' : 'healthy',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function profileDataHealth(?string $tenantId, ?string $locationId, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);

        $latestSnapshotAt = DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('created_at');

        $latestSyncFinishedAt = DB::table('business_profile_sync_runs')
            ->where('status', 'completed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('finished_at');

        $recentFailures = DB::table('business_profile_sync_runs')
            ->where('status', 'failed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->where('finished_at', '>=', now()->subDays(7))
            ->count();

        $snapshotsLast24h = DB::table('business_profile_snapshots')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->where('created_at', '>=', now()->subDay())
            ->count();

        $stale = $latestSnapshotAt === null || Carbon::parse($latestSnapshotAt)->lt($threshold);

        return [
            'latest_profile_snapshot_at' => $latestSnapshotAt,
            'latest_sync_finished_at' => $latestSyncFinishedAt,
            'recent_failures_7d' => $recentFailures,
            'snapshots_imported_last_24h' => $snapshotsLast24h,
            'max_age_hours' => $maxAgeHours,
            'stale' => $stale,
            'status' => $stale ? 'stale' : 'healthy',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function liveCheckHealth(?string $tenantId, ?string $locationId, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);

        $latestCheck = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->orderByDesc('updated_at')
            ->first();

        $latestCompletedAt = $latestCheck?->last_checked_at ?? $latestCheck?->updated_at;
        $latestStatus = $latestCheck?->status ?? null;

        $latestSuccess = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->where('status', 'completed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('last_checked_at');

        $latestFailure = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->where('status', 'failed')
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->max('last_checked_at');

        $pendingCount = DB::table('location_seo_provider_tasks')
            ->where('provider', 'dataforseo')
            ->whereIn('status', ['pending', 'running', 'processing'])
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->count();

        $stale = $latestCompletedAt === null || Carbon::parse($latestCompletedAt)->lt($threshold);
        $status = $latestCompletedAt === null ? 'no_data' : ($stale ? 'stale' : ($latestStatus === 'failed' ? 'failing' : 'healthy'));

        return [
            'latest_check_at' => $latestCompletedAt,
            'latest_check_status' => $latestStatus,
            'latest_success_at' => $latestSuccess,
            'latest_failure_at' => $latestFailure,
            'pending_count' => $pendingCount,
            'max_age_hours' => $maxAgeHours,
            'stale' => $stale,
            'status' => $status,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function policyCacheHealth(GoogleReviewPolicySourceService $policyService, int $maxAgeHours): array
    {
        $threshold = now()->subHours($maxAgeHours);
        $snapshot = $policyService->snapshot();

        $lastCheckedAt = $snapshot['policy_last_checked_at'] ?? null;
        $sourceStatus = $snapshot['policy_source_status'] ?? 'missing';
        $changeLog = $policyService->changeLog();
        $warnings = $snapshot['warnings'] ?? [];

        $stale = match ($sourceStatus) {
            'live_cached' => $lastCheckedAt !== null && Carbon::parse($lastCheckedAt)->lt($threshold),
            'stale_cached' => true,
            'static_fallback' => true,
            default => true,
        };

        $recommendedAction = match ($sourceStatus) {
            'live_cached' => $stale ? 'refresh_policy_cache' : 'no_action',
            'stale_cached' => 'refresh_policy_cache',
            'static_fallback' => 'investigate_policy_refresh',
            default => 'investigate_policy_refresh',
        };

        $fallbackAcceptable = $sourceStatus === 'static_fallback' && count($changeLog) === 0;

        return [
            'policy_source_status' => $sourceStatus,
            'last_checked_at' => $lastCheckedAt,
            'category_pack_changes' => count($changeLog),
            'max_age_hours' => $maxAgeHours,
            'stale' => $stale,
            'fallback_acceptable' => $fallbackAcceptable,
            'recommended_action' => $recommendedAction,
            'warnings' => $warnings,
            'status' => $sourceStatus,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function queueHealth(): array
    {
        $jobsCount = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
        $failedJobsCount = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;

        $pendingByQueue = [];
        if (Schema::hasTable('jobs')) {
            $pendingByQueue = DB::table('jobs')
                ->selectRaw('queue, COUNT(*) as count')
                ->groupBy('queue')
                ->pluck('count', 'queue')
                ->all();
        }

        // Failed jobs detail
        $failedJobsLatest = null;
        $failedJobsOldest = null;
        $staleFailedJobs = false;

        $recentFailedSummary = [];
        if (Schema::hasTable('failed_jobs') && $failedJobsCount > 0) {
            $recentFailedSummary = DB::table('failed_jobs')
                ->latest('failed_at')
                ->limit(3)
                ->get(['queue', 'failed_at'])
                ->map(fn ($row) => [
                    'queue' => $row->queue,
                    'failed_at' => $row->failed_at,
                ])
                ->toArray();

            $failedJobsLatest = DB::table('failed_jobs')->max('failed_at');
            $failedJobsOldest = DB::table('failed_jobs')->min('failed_at');

            if ($failedJobsOldest !== null) {
                $staleFailedJobs = Carbon::parse($failedJobsOldest)->diffInDays(now()) > 14;
            }
        }

        [$horizon, $horizonReason, $queuesCovered] = $this->horizonStatus();

        return [
            'jobs_count' => $jobsCount,
            'failed_jobs_count' => $failedJobsCount,
            'failed_jobs_latest' => $failedJobsLatest,
            'failed_jobs_oldest' => $failedJobsOldest,
            'stale_failed_jobs' => $staleFailedJobs,
            'queues_covered' => $queuesCovered,
            'pending_by_queue' => $pendingByQueue,
            'recent_failed_summary' => $recentFailedSummary,
            'horizon_status' => $horizon,
            'horizon_reason' => $horizonReason,
            'status' => $horizon === 'healthy' ? 'healthy' : ($horizon === 'warning' ? 'warning' : 'failing'),
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: array<string>}
     */
    private function horizonStatus(): array
    {
        // Prefer DB-based horizon_masters if the table exists (some deployments use DB driver)
        if (Schema::hasTable('horizon_masters')) {
            return $this->horizonStatusFromDatabase();
        }

        return $this->horizonStatusFromRedis();
    }

    /**
     * @return array{0: string, 1: string, 2: array<string>}
     */
    private function horizonStatusFromDatabase(): array
    {
        try {
            $master = DB::table('horizon_masters')
                ->orderByDesc('id')
                ->first();

            if ($master === null) {
                return ['unknown', 'No Horizon master records found in database', []];
            }

            $status = $master->status ?? 'unknown';
            $lastSeen = DB::table('horizon_masters')
                ->where('status', $status)
                ->max('updated_at');

            if ($lastSeen !== null && Carbon::parse($lastSeen)->diffInMinutes(now()) > 10) {
                return [
                    'warning',
                    "Horizon master status is '{$status}' but last seen over 10 minutes ago",
                    [],
                ];
            }

            $mappedStatus = $status === 'running' ? 'healthy' : 'warning';

            return [$mappedStatus, "Horizon master reports status: {$status}", []];
        } catch (\Throwable $e) {
            return ['unknown', 'Horizon database check failed: '.$e->getMessage(), []];
        }
    }

    /**
     * @return array{0: string, 1: string, 2: array<string>}
     */
    private function horizonStatusFromRedis(): array
    {
        try {
            $redis = Redis::connection('horizon');

            $masters = $redis->zrange('masters', 0, -1);

            if (empty($masters)) {
                return ['failing', 'No Horizon masters found in Redis — Horizon may not be running', []];
            }

            $runningMasters = [];
            $queuesCovered = [];

            foreach ($masters as $masterName) {
                $masterData = $redis->hgetall('master:'.$masterName);

                if (($masterData['status'] ?? '') === 'running') {
                    $runningMasters[] = $masterName;
                }

                // Extract queues from supervisors
                $supervisors = json_decode($masterData['supervisors'] ?? '[]', true);
                if (is_array($supervisors)) {
                    foreach ($supervisors as $supervisorName) {
                        $supervisorData = $redis->hgetall('supervisor:'.$supervisorName);
                        $options = json_decode($supervisorData['options'] ?? '{}', true);
                        $queueStr = $options['queue'] ?? '';
                        if (filled($queueStr)) {
                            foreach (explode(',', $queueStr) as $q) {
                                $q = trim($q);
                                if (filled($q) && ! in_array($q, $queuesCovered)) {
                                    $queuesCovered[] = $q;
                                }
                            }
                        }
                    }
                }
            }

            if (empty($runningMasters)) {
                return [
                    'warning',
                    'Horizon masters found in Redis but none are in running state',
                    $queuesCovered,
                ];
            }

            return ['healthy', 'Horizon is running with '.count($runningMasters).' active master(s)', $queuesCovered];
        } catch (\Throwable $e) {
            return ['unknown', 'Redis connection unavailable for Horizon status: '.$e->getMessage(), []];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function providerWarnings(?string $tenantId): array
    {
        $warnings = [];
        $configWarningCount = 0;
        $notFoundCount = 0;
        $affectedTenantIds = [];
        $affectedLocationIds = [];

        // Check review sync run failures (last 7 days) — has error_message column
        if (Schema::hasTable('review_sync_runs')) {
            $recentReviewFailures = DB::table('review_sync_runs')
                ->where('status', 'failed')
                ->where('finished_at', '>=', now()->subDays(7))
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->get(['tenant_id', 'location_id', 'error_message']);

            foreach ($recentReviewFailures as $failure) {
                $msg = $failure->error_message ?? '';

                if (str_contains($msg, '40102') || stripos($msg, 'config') !== false) {
                    $configWarningCount++;
                } elseif (str_contains($msg, '40403') || stripos($msg, 'not found') !== false) {
                    $notFoundCount++;
                }

                if (! in_array($failure->tenant_id, $affectedTenantIds, true)) {
                    $affectedTenantIds[] = $failure->tenant_id;
                }

                if (! in_array($failure->location_id, $affectedLocationIds, true)) {
                    $affectedLocationIds[] = $failure->location_id;
                }
            }

            $totalReviewFailures = $recentReviewFailures->count();
            if ($totalReviewFailures > 0) {
                $warnings[] = [
                    'type' => 'review_sync_failures',
                    'count' => $totalReviewFailures,
                    'message' => "{$totalReviewFailures} review sync run(s) failed in the last 7 days",
                    'recommended_action' => 'investigate_review_sync_logs',
                ];
            }
        }

        // Check business profile sync run failures
        if (Schema::hasTable('business_profile_sync_runs')) {
            $recentProfileFailures = DB::table('business_profile_sync_runs')
                ->where('status', 'failed')
                ->where('finished_at', '>=', now()->subDays(7))
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->count();

            if ($recentProfileFailures > 0) {
                $warnings[] = [
                    'type' => 'profile_sync_failures',
                    'count' => $recentProfileFailures,
                    'message' => "{$recentProfileFailures} business profile sync run(s) failed in the last 7 days",
                    'recommended_action' => 'investigate_profile_sync_logs',
                ];
            }
        }

        // AI config health
        $aiConfigWarnings = [];

        // Review Replies
        $replyModel = config('services.greplio.openai_reply_model');
        $replyReasoning = config('services.greplio.openai_reply_reasoning_effort', 'low');
        $replyMaxTokens = config('services.greplio.openai_reply_max_output_tokens');
        $replyAiEnabled = (bool) config('services.greplio.ai_reply_drafts_enabled', false);
        $replyHasModel = filled($replyModel);
        $replyMaxTokensConfigured = $replyMaxTokens !== null && $replyMaxTokens !== '' && $replyMaxTokens !== false;

        if ($replyAiEnabled && ! $replyHasModel) {
            $aiConfigWarnings[] = [
                'type' => 'missing_reply_model',
                'message' => 'AI review replies are enabled but no GREPLIO_OPENAI_REPLY_MODEL is configured.',
                'recommended_action' => 'set_greplio_openai_reply_model',
            ];
        }

        // Location SEO
        $seoModel = config('services.greplio.location_seo_model');
        $seoReasoning = config('services.greplio.location_seo_openai_reasoning_effort', 'low');
        $seoMaxTokens = config('services.greplio.location_seo_openai_max_output_tokens');
        $seoAiEnabled = (bool) config('services.greplio.location_seo_ai_enabled', true);
        $seoHasModel = filled($seoModel);
        $seoMaxTokensConfigured = $seoMaxTokens !== null && $seoMaxTokens !== '' && $seoMaxTokens !== false;

        if ($seoAiEnabled && ! $seoHasModel) {
            $aiConfigWarnings[] = [
                'type' => 'missing_seo_model',
                'message' => 'Location SEO AI is enabled but no GREPLIO_LOCATION_SEO_MODEL is configured.',
                'recommended_action' => 'set_greplio_location_seo_model',
            ];
        }

        $seoMaxTokensHuge = false;
        if ($seoMaxTokensConfigured) {
            $seoTokensVal = (int) $seoMaxTokens;
            if ($seoTokensVal > 16384) {
                $seoMaxTokensHuge = true;
                $aiConfigWarnings[] = [
                    'type' => 'seo_max_output_tokens_huge',
                    'message' => "Location SEO max_output_tokens is {$seoTokensVal}. Consider leaving blank to use OpenAI defaults instead.",
                    'recommended_action' => 'set_blank_for_no_app_side_cap',
                ];
            }
        }

        // Reportability
        $reportabilityAiEnabled = (bool) config('services.greplio.review_reportability_ai_enabled', false);
        $reportabilityProvider = config('services.greplio.review_reportability_provider', 'deterministic');
        $reportabilityModel = config('services.greplio.review_reportability_model');
        $reportabilityReasoning = config('services.greplio.review_reportability_reasoning_effort');
        $reportabilityMaxTokens = config('services.greplio.review_reportability_max_output_tokens');
        $reportabilityHasModel = filled($reportabilityModel);
        $reportabilityMaxTokensConfigured = $reportabilityMaxTokens !== null && $reportabilityMaxTokens !== '' && $reportabilityMaxTokens !== false;

        if ($reportabilityAiEnabled && $reportabilityProvider === 'openai' && ! $reportabilityHasModel) {
            $aiConfigWarnings[] = [
                'type' => 'missing_reportability_model',
                'message' => 'Reportability AI is enabled but no GREPLIO_OPENAI_REPORTABILITY_MODEL is configured.',
                'recommended_action' => 'set_greplio_openai_reportability_model',
            ];
        }

        $reportabilityAiMode = $reportabilityAiEnabled && $reportabilityHasModel
            ? 'ai_first'
            : 'deterministic_policy_based';

        // Risk Alert Triage
        $riskTriageModel = config('services.greplio.risk_triage_model');
        $riskTriageReasoning = config('services.greplio.risk_triage_reasoning_effort');
        $riskTriageMaxTokens = config('services.greplio.risk_triage_max_output_tokens');
        $riskTriageHasModel = filled($riskTriageModel);
        $riskTriageMaxTokensConfigured = $riskTriageMaxTokens !== null && $riskTriageMaxTokens !== '' && $riskTriageMaxTokens !== false;

        // Risk Alerts: AI-first in command/job path when enabled and configured
        $riskTriageAiEnabled = (bool) config('services.greplio.risk_triage_ai_enabled', false);
        $riskAlertTriageMode = $riskTriageAiEnabled && $riskTriageHasModel ? 'ai_first_command_job_only' : 'deterministic';

        if ($riskTriageAiEnabled && ! $riskTriageHasModel) {
            $aiConfigWarnings[] = [
                'type' => 'missing_risk_triage_model',
                'message' => 'Risk Alert AI triage is enabled but no GREPLIO_OPENAI_RISK_TRIAGE_MODEL is configured.',
                'recommended_action' => 'set_greplio_openai_risk_triage_model',
            ];
        }

        $modelDiffers = false;
        $modelsWithValues = array_filter([$replyModel, $seoModel, $reportabilityModel, $riskTriageModel], fn ($m) => filled($m));
        if (count($modelsWithValues) >= 2) {
            $uniqueModels = array_unique($modelsWithValues);
            if (count($uniqueModels) > 1) {
                $modelDiffers = true;
                $aiConfigWarnings[] = [
                    'type' => 'ai_models_differ',
                    'message' => 'AI models differ across modules: '.implode(', ', $uniqueModels),
                    'recommended_action' => 'review_ai_model_configuration',
                ];
            }
        }

        $anyAiIssues = ! empty($aiConfigWarnings);

        $anyProviderIssues = $configWarningCount > 0 || $notFoundCount > 0 || ! empty($warnings) || $anyAiIssues;

        return [
            'has_warnings' => $anyProviderIssues,
            'dataforseo_config_warnings' => $configWarningCount,
            'dataforseo_not_found_warnings' => $notFoundCount,
            'affected_tenant_ids' => $affectedTenantIds,
            'affected_location_ids' => $affectedLocationIds,
            'recommended_action' => $anyProviderIssues ? 'review_provider_configuration_and_location_mappings' : 'no_action',
            'warnings' => $warnings,
            'ai_config' => [
                'review_reply_enabled' => $replyAiEnabled,
                'review_reply_provider' => (string) config('services.greplio.reply_draft_provider', 'rule_based'),
                'review_reply_mode' => $replyAiEnabled && $replyHasModel ? 'ai_enabled' : ($replyAiEnabled ? 'fallback_only' : 'disabled'),
                'review_reply_ai_model' => $replyModel ?: null,
                'review_reply_reasoning_effort' => $replyHasModel ? $replyReasoning : null,
                'review_reply_max_output_tokens_configured' => $replyAiEnabled ? ($replyMaxTokensConfigured ? 'yes' : 'no') : 'n/a',
                'review_reply_max_output_tokens' => $replyMaxTokensConfigured ? (int) $replyMaxTokens : null,

                'location_seo_ai_model' => $seoModel ?: null,
                'location_seo_reasoning_effort' => $seoHasModel ? $seoReasoning : null,
                'location_seo_max_output_tokens_configured' => $seoAiEnabled ? ($seoMaxTokensConfigured ? 'yes' : 'no') : 'n/a',
                'location_seo_max_output_tokens' => $seoMaxTokensConfigured ? (int) $seoMaxTokens : null,
                'seo_max_output_tokens_huge_warning' => $seoMaxTokensHuge,

                'reportability_ai_mode' => $reportabilityAiMode,
                'reportability_enabled' => $reportabilityAiEnabled,
                'reportability_ai_model' => $reportabilityAiEnabled ? ($reportabilityModel ?: null) : null,
                'reportability_reasoning_effort' => $reportabilityAiEnabled ? ($reportabilityReasoning ?: 'low') : null,
                'reportability_max_output_tokens_configured' => $reportabilityAiEnabled ? ($reportabilityMaxTokensConfigured ? 'yes' : 'no') : 'n/a',

                'risk_alert_triage_mode' => $riskAlertTriageMode,
                'risk_alert_enabled' => (bool) config('services.greplio.risk_triage_ai_enabled', false),
                'risk_alert_ai_model' => $riskAlertTriageMode !== 'deterministic' ? ($riskTriageModel ?: null) : null,
                'risk_alert_reasoning_effort' => $riskAlertTriageMode !== 'deterministic' ? ($riskTriageReasoning ?: 'low') : null,
                'risk_alert_max_output_tokens_configured' => $riskAlertTriageMode !== 'deterministic' ? ($riskTriageMaxTokensConfigured ? 'yes' : 'no') : 'n/a',
                'risk_alert_table_render_ai' => false,

                'models_differ' => $modelDiffers,
                'warnings' => $aiConfigWarnings,
            ],
            'status' => $anyProviderIssues ? 'warning' : 'healthy',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function aiFallbackHealth(?string $tenantId): array
    {
        $replyAiEnabled = (bool) config('services.greplio.ai_reply_drafts_enabled', false);
        $warnings = [];
        $fallbackStats = [
            'review_replies' => ['total' => 0, 'ai' => 0, 'fallback' => 0, 'provider_disabled' => 0],
        ];

        // Check review reply drafts for recent provider_disabled when AI is enabled
        if ($replyAiEnabled) {
            $recentCutoff = now()->subHours(24);

            $replyQuery = ReviewReplyDraft::query()
                ->where('created_at', '>=', $recentCutoff)
                ->when($tenantId, fn ($q) => $q->where('tenant_id', (int) $tenantId));

            $fallbackStats['review_replies']['total'] = (clone $replyQuery)->count();

            $fallbackStats['review_replies']['ai'] = (clone $replyQuery)
                ->where('metadata->generation_source', 'ai')
                ->count();

            $fallbackStats['review_replies']['fallback'] = (clone $replyQuery)
                ->where('metadata->generation_source', 'fallback')
                ->count();

            $providerDisabledCount = (clone $replyQuery)
                ->where('metadata->fallback_reason', 'provider_disabled')
                ->count();
            $fallbackStats['review_replies']['provider_disabled'] = $providerDisabledCount;

            if ($providerDisabledCount > 0) {
                $warnings[] = [
                    'feature' => 'review_replies',
                    'type' => 'provider_disabled_detected',
                    'count' => $providerDisabledCount,
                    'message' => "{$providerDisabledCount} recent reply draft(s) have fallback_reason=provider_disabled while AI is enabled.",
                    'recommended_action' => 'Run greplio:regenerate-review-replies --tenant='.($tenantId ?? 'TENANT_ID').' --only-provider-disabled --force',
                ];
            }

            // Check for provider_attempted=false on recent imported reviews
            $notAttempted = (clone $replyQuery)
                ->where('metadata->generation_trigger', 'dataforseo_import')
                ->where('metadata->provider_attempted', false)
                ->count();

            if ($notAttempted > 0) {
                $warnings[] = [
                    'feature' => 'review_replies',
                    'type' => 'imported_provider_not_attempted',
                    'count' => $notAttempted,
                    'message' => "{$notAttempted} recent imported review reply draft(s) have provider_attempted=false while AI is enabled.",
                    'recommended_action' => 'Check AiReplySetting for tenant and run health audit.',
                ];
            }
        }

        $hasWarnings = ! empty($warnings);

        return [
            'checked_at' => now()->toISOString(),
            'has_warnings' => $hasWarnings,
            'ai_enabled_features' => [
                'review_replies' => $replyAiEnabled,
                'reportability' => (bool) config('services.greplio.review_reportability_ai_enabled', false),
                'risk_triage' => (bool) config('services.greplio.risk_triage_ai_enabled', false),
                'location_seo' => (bool) config('services.greplio.location_seo_ai_enabled', true),
            ],
            'fallback_stats' => $fallbackStats,
            'warnings' => $warnings,
            'status' => $hasWarnings ? 'warning' : 'healthy',
        ];
    }

    private function cronRecommendation(): array
    {
        $recommended = '* * * * * cd /root/project/greplio && /usr/bin/php artisan schedule:run >> /root/project/greplio/storage/logs/scheduler.log 2>&1';

        // Check if scheduler.log is being written to (evidence cron output is captured)
        $schedulerLogPath = storage_path('logs/scheduler.log');
        $logExists = file_exists($schedulerLogPath);
        $logAge = $logExists ? Carbon::createFromTimestamp(filemtime($schedulerLogPath)) : null;
        $logRecent = $logAge !== null && $logAge->diffInMinutes(now()) < 30;

        $needsAttention = false;
        $suggestion = '';

        if (! $logRecent) {
            $needsAttention = true;
            $suggestion = 'Scheduler log is stale or missing. Ensure crontab entry captures output to scheduler.log.';
        }

        // Check if we can detect /dev/null usage (heuristic: scheduler.log exists but is tiny)
        if ($logExists && filesize($schedulerLogPath) === 0) {
            $needsAttention = true;
            $suggestion = 'Scheduler log exists but is empty. Cron output may be discarded to /dev/null.';
        }

        return [
            'recommended_cron_entry' => $recommended,
            'needs_attention' => $needsAttention,
            'suggestion' => $suggestion ?: 'Cron appears to be logging scheduler output correctly.',
            'status' => $needsAttention ? 'warning' : 'healthy',
        ];
    }

    private function monitoredLocationsCount(?string $tenantId): int
    {
        return DB::table('locations')
            ->where('status', LocationStatus::ACTIVE)
            ->whereExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('external_location_identities')
                    ->whereColumn('external_location_identities.location_id', 'locations.id')
                    ->where('external_location_identities.provider_slug', 'google')
                    ->whereNotNull('external_location_identities.place_id');
            })
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->count();
    }

    private function anyStaleOrWarning(array $report): bool
    {
        $anyStale = ($report['review_import_health']['stale'] ?? false)
            || ($report['profile_data_health']['stale'] ?? false)
            || ($report['live_check_health']['stale'] ?? false)
            || ($report['policy_cache_health']['stale'] ?? false);

        $anyWarning = ($report['queue_health']['status'] ?? '') === 'failing'
            || ($report['provider_warnings']['has_warnings'] ?? false)
            || ($report['cron_recommendation']['needs_attention'] ?? false);

        return $anyStale || $anyWarning;
    }

    private function renderReport(array $report): void
    {
        $this->newLine();
        $this->info('=== Greplio Advanced Monitoring Health ===');
        $this->line('Database: '.$report['database']);
        $this->line('Tenants: '.$report['tenants_count']);
        $this->line('Monitored locations: '.$report['monitored_locations_count']);
        $this->line('Checked at: '.$report['checked_at']);

        $this->renderSection('A. Review Import Health', $report['review_import_health'], [
            'Latest review imported' => 'latest_review_imported_at',
            'Latest sync finished' => 'latest_sync_finished_at',
            'Recent failures (7d)' => 'recent_failures_7d',
            'Reviews in last 24h' => 'reviews_imported_last_24h',
            'Stale' => 'stale',
            'Status' => 'status',
        ]);

        $this->renderSection('B. Google Profile Data Health', $report['profile_data_health'], [
            'Latest profile snapshot' => 'latest_profile_snapshot_at',
            'Latest sync finished' => 'latest_sync_finished_at',
            'Recent failures (7d)' => 'recent_failures_7d',
            'Snapshots in last 24h' => 'snapshots_imported_last_24h',
            'Stale' => 'stale',
            'Status' => 'status',
        ]);

        $this->renderSection('C. Google Live Checks Health', $report['live_check_health'], [
            'Latest check' => 'latest_check_at',
            'Latest status' => 'latest_check_status',
            'Latest success' => 'latest_success_at',
            'Latest failure' => 'latest_failure_at',
            'Pending checks' => 'pending_count',
            'Stale' => 'stale',
            'Status' => 'status',
        ]);

        $this->renderSection('D. Google Review Policy Cache Health', $report['policy_cache_health'], [
            'Source status' => 'policy_source_status',
            'Last checked' => 'last_checked_at',
            'Category pack changes' => 'category_pack_changes',
            'Stale' => 'stale',
            'Fallback acceptable' => 'fallback_acceptable',
            'Recommended action' => 'recommended_action',
            'Status' => 'status',
        ]);

        $this->renderSection('E. Queue / Horizon Health', $report['queue_health'], [
            'Jobs in queue' => 'jobs_count',
            'Failed jobs' => 'failed_jobs_count',
            'Failed jobs oldest' => 'failed_jobs_oldest',
            'Failed jobs latest' => 'failed_jobs_latest',
            'Stale failed jobs' => 'stale_failed_jobs',
            'Queues covered' => 'queues_covered',
            'Horizon status' => 'horizon_status',
            'Horizon detail' => 'horizon_reason',
            'Status' => 'status',
        ]);

        if (! empty($report['queue_health']['pending_by_queue'])) {
            $this->line('');
            $this->line('Pending jobs by queue:');
            foreach ($report['queue_health']['pending_by_queue'] as $queue => $count) {
                $this->line("  {$queue}: {$count}");
            }
        }

        $this->renderSection('F. Provider / API Warnings', $report['provider_warnings'], [
            'Has warnings' => 'has_warnings',
            'DataForSEO config warnings' => 'dataforseo_config_warnings',
            'DataForSEO not found warnings' => 'dataforseo_not_found_warnings',
            'Affected tenants' => 'affected_tenant_ids',
            'Affected locations' => 'affected_location_ids',
            'Recommended action' => 'recommended_action',
            'Status' => 'status',
        ]);

        $this->renderAiConfigSection($report['provider_warnings']['ai_config'] ?? []);

        $this->renderAiFallbackSection($report['ai_fallback_health'] ?? []);

        if (! empty($report['ai_fallback_health']['warnings'] ?? [])) {
            $this->line('');
            $this->warn('AI fallback warnings:');
            foreach ($report['ai_fallback_health']['warnings'] as $warning) {
                $this->warn("  [{$warning['feature']}] {$warning['message']}");
                $this->line("    Recommended: {$warning['recommended_action']}");
            }
        }

        $this->renderSection('H. Cron Configuration', $report['cron_recommendation'], [
            'Recommended cron entry' => 'recommended_cron_entry',
            'Needs attention' => 'needs_attention',
            'Suggestion' => 'suggestion',
            'Status' => 'status',
        ]);
    }

    private function renderAiFallbackSection(array $fallback): void
    {
        $this->newLine();
        $this->line('<fg=bright-yellow>I. AI Fallback Health</>');

        $hasWarnings = (bool) ($fallback['has_warnings'] ?? false);
        $this->line('  Has warnings: '.($hasWarnings ? '<fg=red>⚠ YES</>' : '<fg=green>✓ No</>'));

        $features = $fallback['ai_enabled_features'] ?? [];
        $this->line('  AI features enabled:');
        $this->line('    Review replies: '.($features['review_replies'] ?? false ? '<fg=green>yes</>' : '<fg=gray>no</>'));
        $this->line('    Reportability: '.($features['reportability'] ?? false ? '<fg=green>yes</>' : '<fg=gray>no</>'));
        $this->line('    Risk triage: '.($features['risk_triage'] ?? false ? '<fg=green>yes</>' : '<fg=gray>no</>'));
        $this->line('    Location SEO: '.($features['location_seo'] ?? false ? '<fg=green>yes</>' : '<fg=gray>no</>'));

        $replyStats = $fallback['fallback_stats']['review_replies'] ?? [];
        $providerDisabled = (int) ($replyStats['provider_disabled'] ?? 0);
        $this->line('  Recent reply fallback count (24h): '.($replyStats['fallback'] ?? 0));
        $this->line('  Recent reply provider_disabled: '.($providerDisabled > 0 ? '<fg=red>'.$providerDisabled.'</>' : '<fg=green>0</>'));

        $status = (string) ($fallback['status'] ?? 'healthy');
        $this->line('  Status: '.($status === 'healthy' ? '<fg=green>'.$status.'</>' : '<fg=yellow>'.$status.'</>'));
    }

    private function renderAiConfigSection(array $aiConfig): void
    {
        $this->newLine();
        $this->line('<fg=bright-yellow>G. AI Model Configuration</>');

        // Reviews & A.I. Replies
        $this->line('  <fg=cyan>Reviews & A.I. Replies</>');
        $this->renderAiSubKeys([
            'Enabled' => 'review_reply_enabled',
            'Provider' => 'review_reply_provider',
            'Mode' => 'review_reply_mode',
            'Model' => 'review_reply_ai_model',
            'Reasoning Effort' => 'review_reply_reasoning_effort',
            'Max Output Tokens Configured' => 'review_reply_max_output_tokens_configured',
        ], $aiConfig);

        // Reportable Reviews
        $this->line('');
        $this->line('  <fg=cyan>Reportable Reviews</>');
        $this->renderAiSubKeys([
            'Enabled' => 'reportability_enabled',
            'Mode' => 'reportability_ai_mode',
            'Model' => 'reportability_ai_model',
            'Reasoning Effort' => 'reportability_reasoning_effort',
            'Max Output Tokens Configured' => 'reportability_max_output_tokens_configured',
        ], $aiConfig);

        // Risk Alerts
        $this->line('');
        $this->line('  <fg=cyan>Risk Alerts</>');
        $this->renderAiSubKeys([
            'Enabled' => 'risk_alert_enabled',
            'Mode' => 'risk_alert_triage_mode',
            'Model' => 'risk_alert_ai_model',
            'Reasoning Effort' => 'risk_alert_reasoning_effort',
            'Max Output Tokens Configured' => 'risk_alert_max_output_tokens_configured',
            'Table Render AI Calls' => 'risk_alert_table_render_ai',
        ], $aiConfig);

        // Location SEO
        $this->line('');
        $this->line('  <fg=cyan>Location SEO</>');
        $this->renderAiSubKeys([
            'Model' => 'location_seo_ai_model',
            'Reasoning Effort' => 'location_seo_reasoning_effort',
            'Max Output Tokens Configured' => 'location_seo_max_output_tokens_configured',
        ], $aiConfig);

        $warnings = $aiConfig['warnings'] ?? [];
        if (! empty($warnings)) {
            $this->line('');
            foreach ($warnings as $warning) {
                $this->line('  <fg=red>⚠ '.($warning['message'] ?? $warning['type'] ?? 'AI config warning').'</>');
            }
        }
    }

    /**
     * @param  array<string, string>  $keys
     * @param  array<string, mixed>  $aiConfig
     */
    private function renderAiSubKeys(array $keys, array $aiConfig): void
    {
        foreach ($keys as $label => $key) {
            $value = $aiConfig[$key] ?? null;

            if ($value === null) {
                $value = '<fg=gray>n/a</>';
            } elseif (is_string($value) && $value === 'n/a') {
                $value = '<fg=gray>n/a</>';
            } elseif (is_bool($value)) {
                $value = $value ? '<fg=green>yes</>' : '<fg=red>no</>';
            }

            $this->line("    {$label}: {$value}");
        }
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  array<string, string>  $fields
     */
    private function renderSection(string $title, array $section, array $fields): void
    {
        $this->newLine();
        $this->line("<fg=bright-yellow>{$title}</>");

        foreach ($fields as $label => $key) {
            $value = $section[$key] ?? null;

            if (is_bool($value)) {
                $value = $value ? '<fg=red>⚠ YES</>' : '<fg=green>✓ No</>';
            } elseif (is_array($value)) {
                $value = empty($value) ? '<fg=gray>none</>' : '<fg=yellow>'.implode(', ', $value).'</>';
            } elseif ($value === null) {
                $value = '<fg=gray>never</>';
            } elseif (is_string($value) && $this->looksLikeTimestamp($value)) {
                $value = $value.' <fg=gray>('.Carbon::parse($value)->diffForHumans().')</>';
            }

            $this->line("  {$label}: {$value}");
        }
    }

    private function looksLikeTimestamp(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value);
    }
}
