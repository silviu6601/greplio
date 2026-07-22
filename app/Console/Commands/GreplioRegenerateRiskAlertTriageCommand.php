<?php

namespace App\Console\Commands;

use App\Constants\ReviewRiskAlertStatus;
use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\ReviewRiskTriageService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('greplio:regenerate-risk-alert-triage
    {--tenant= : Tenant id}
    {--location= : Location id}
    {--force : Overwrite existing triage}
    {--dry-run : Show counts without writing}
    {--limit= : Max alerts to process}
    {--only-open : Only process open alerts (default true)}
    {--review-id= : Process a single alert by review id}
    {--use-ai : Use AI for triage generation}')]
#[Description('Regenerate risk alert triage suggestions using deterministic rules and optional AI. Use --dry-run to simulate without DB writes or AI API calls.')]
class GreplioRegenerateRiskAlertTriageCommand extends Command
{
    public function handle(ReviewRiskTriageService $triageService): int
    {
        $tenantId = $this->option('tenant');
        $locationId = $this->option('location');
        $reviewId = $this->option('review-id') !== null ? (int) $this->option('review-id') : null;
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $onlyOpen = (bool) ($this->option('only-open') ?? true);
        $useAi = (bool) ($this->option('use-ai') ?? (bool) config('services.greplio.risk_triage_ai_enabled', false));

        // AI model validation before API calls
        if ($useAi && ! $dryRun) {
            $model = config('services.greplio.risk_triage_model');
            if (blank($model)) {
                $this->error('AI is enabled for risk triage but no model is configured (GREPLIO_OPENAI_RISK_TRIAGE_MODEL).');

                return self::FAILURE;
            }
            $apiKey = config('services.greplio.openai_api_key', config('services.openai.api_key'));
            if (blank($apiKey)) {
                $this->error('AI is enabled for risk triage but no API key is configured.');

                return self::FAILURE;
            }
        }

        // Brand voice context
        $brandVoice = null;

        if ($tenantId !== null) {
            $brandVoice = BrandVoiceSetting::query()->where('tenant_id', (int) $tenantId)->first();
        }

        $this->info('=== Risk Alert Triage Regeneration ===');

        $industry = IndustryOnboardingSetting::query()
            ->where('tenant_id', (int) $tenantId)
            ->first();

        $this->info('Business type: '.($industry?->industry ?? 'none'));
        $this->info('Brand voice loaded: '.($brandVoice !== null ? 'yes' : 'no'));

        if ($brandVoice !== null) {
            $this->info('  Tone: '.$brandVoice->tone);

            if ($brandVoice->compliance_notes !== null) {
                $this->info('  Compliance notes: '.$brandVoice->compliance_notes);
            }
        }

        $this->info('Dry run: '.($dryRun ? 'yes' : 'no'));
        $this->info('Force: '.($force ? 'yes' : 'no'));
        $this->info('Use AI: '.($useAi ? 'yes' : 'no'));
        $this->info('');

        $query = ReviewRiskAlert::query()->with(['review', 'tenant', 'location']);

        if ($tenantId !== null) {
            $query->where('tenant_id', (int) $tenantId);
        }

        if ($locationId !== null) {
            $query->where('location_id', (int) $locationId);
        }

        if ($reviewId !== null) {
            $query->where('review_id', $reviewId);
        }

        if ($onlyOpen) {
            $query->where('status', ReviewRiskAlertStatus::OPEN);
        }

        if ($limit !== null) {
            $query->limit($limit);
        }

        $query->orderBy('id');

        // Pre-run count estimate
        $estimatedRowCount = (clone $query)->count();
        $this->info('Estimated alert count: '.$estimatedRowCount);
        if ($limit !== null) {
            $this->info('Limit: '.$limit);
        }
        if ($dryRun) {
            $this->info('Dry run: No database writes or AI API calls will be made');
        }
        $this->info('');

        $total = 0;
        $written = 0;
        $deterministic = 0;
        $aiSaved = 0;
        $deterministicFallback = 0;
        $fallbackSaved = 0;
        $skippedExisting = 0;
        $skippedClosed = 0;
        $highCriticalBlocked = 0;

        $query->chunkById(100, function ($alerts) use (
            &$total, &$written, &$deterministic, &$aiSaved, &$deterministicFallback, &$fallbackSaved,
            &$skippedExisting, &$skippedClosed, &$highCriticalBlocked,
            $triageService, $force, $dryRun, $useAi
        ): void {
            foreach ($alerts as $alert) {
                $total++;

                if ($alert->status !== ReviewRiskAlertStatus::OPEN) {
                    $skippedClosed++;

                    continue;
                }

                if ($dryRun) {
                    // Dry-run: inspect existing triage without recomputing
                    $triage = $alert->metadata['risk_alert_triage'] ?? null;
                    $triageSource = $triage['source'] ?? 'none';
                    $triageModel = $triage['model'] ?? 'none';
                    $fallbackUsed = ($triage['fallback_used'] ?? false) ? 'yes' : 'no';
                    $fallbackReason = $triage['fallback_reason'] ?? 'n/a';

                    $this->line("alert_id: {$alert->id} review_id: {$alert->review_id} triage_source: {$triageSource} model: {$triageModel} fallback_used: {$fallbackUsed} fallback_reason: {$fallbackReason} (dry-run, not recomputed)");
                } else {
                    $result = $triageService->computeTriage($alert, $force, $useAi);

                    if (($result['skipped'] ?? false)) {
                        $skippedExisting++;

                        continue;
                    }

                    $written++;
                    $source = $result['source'] ?? 'deterministic';

                    if ($source === ReviewRiskTriageService::SOURCE_DETERMINISTIC_FALLBACK) {
                        $deterministicFallback++;
                    } elseif ($source === ReviewRiskTriageService::SOURCE_DETERMINISTIC) {
                        $deterministic++;
                    } elseif ($source === ReviewRiskTriageService::SOURCE_AI) {
                        $aiSaved++;
                    } else {
                        $fallbackSaved++;
                    }

                    // Emit per-alert triage metadata
                    $triage = $alert->metadata['risk_alert_triage'] ?? null;
                    $triageSource = $triage['source'] ?? 'unknown';
                    $triageModel = $triage['model'] ?? 'none';
                    $fallbackUsed = ($triage['fallback_used'] ?? false) ? 'yes' : 'no';
                    $fallbackReason = $triage['fallback_reason'] ?? 'n/a';

                    $this->line("alert_id: {$alert->id} review_id: {$alert->review_id} triage_source: {$triageSource} model: {$triageModel} fallback_used: {$fallbackUsed} fallback_reason: {$fallbackReason}");

                    // Check high/critical public reply blocked
                    if ($triage !== null && in_array('high_or_critical_public_reply_blocked', $triage['quality_flags'] ?? [], true)) {
                        $highCriticalBlocked++;
                    }
                }
            }
        });

        // Collect quality counters
        $qualityCounts = [
            'rating_only_total' => 0,
            'rating_only_low_rating' => 0,
            'generic_action_total' => 0,
            'public_reply_allowed_true' => 0,
            'public_reply_allowed_false' => 0,
            'ai_drafts_enabled' => 0,
            'ai_drafts_disabled' => 0,
            'stale_replaced' => 0,
            'biggest_risk_counts' => [],
            'severity_counts' => [],
            'triage_version_counts' => [],
        ];

        // Re-query for quality summary
        $summaryQuery = ReviewRiskAlert::query()->where('tenant_id', (int) $tenantId);
        if ($onlyOpen) {
            $summaryQuery->where('status', ReviewRiskAlertStatus::OPEN);
        }
        $reviewGrouped = $summaryQuery->get()->groupBy('review_id');

        foreach ($reviewGrouped as $reviewId => $alerts) {
            $rep = $alerts->first();
            $triage = $rep->metadata['risk_alert_triage'] ?? null;

            if ($triage === null) {
                continue;
            }

            $review = $rep->review;
            $isRO = $review !== null && blank($review->review_text);

            if ($isRO) {
                $qualityCounts['rating_only_total']++;
                if (($triage['biggest_risk_label'] ?? '') === 'Low rating') {
                    $qualityCounts['rating_only_low_rating']++;
                }
            }

            $action = $triage['recommended_next_step'] ?? '';
            if (str_contains($action, 'Manager follow-up required')) {
                $qualityCounts['generic_action_total']++;
            }

            if ($triage['public_reply_allowed'] ?? false) {
                $qualityCounts['public_reply_allowed_true']++;
            } else {
                $qualityCounts['public_reply_allowed_false']++;
            }

            $aiSnapshot = $triage['ai_reply_snapshot'] ?? [];
            if ($aiSnapshot['enabled'] ?? false) {
                $qualityCounts['ai_drafts_enabled']++;
            } else {
                $qualityCounts['ai_drafts_disabled']++;
            }

            if (in_array('sanitized_on_read', $triage['quality_flags'] ?? [], true) ||
                in_array('replaced_stale_triage', $triage['quality_flags'] ?? [], true)) {
                $qualityCounts['stale_replaced']++;
            }

            $risk = $triage['biggest_risk_label'] ?? 'unknown';
            $qualityCounts['biggest_risk_counts'][$risk] = ($qualityCounts['biggest_risk_counts'][$risk] ?? 0) + 1;

            $sev = $triage['severity'] ?? 'unknown';
            $qualityCounts['severity_counts'][$sev] = ($qualityCounts['severity_counts'][$sev] ?? 0) + 1;

            $ver = $triage['version'] ?? 'unknown';
            $qualityCounts['triage_version_counts'][$ver] = ($qualityCounts['triage_version_counts'][$ver] ?? 0) + 1;
        }

        if ($dryRun) {
            $this->info('dry_run_note: No database writes or AI API calls were made');
        }
        $this->info("Total considered: {$total}");
        $this->info("Total written: {$written}");
        $this->info("  Deterministic saved: {$deterministic}");
        $this->info("  Deterministic fallback saved: {$deterministicFallback}");
        $this->info("  AI saved: {$aiSaved}");
        $this->info("  Fallback saved: {$fallbackSaved}");
        $this->info("Skipped (existing): {$skippedExisting}");
        $this->info("Skipped (closed): {$skippedClosed}");
        $this->info('');
        $this->info('=== Quality Summary ===');
        $this->info('Unique reviews grouped: '.count($reviewGrouped));
        $this->info("Rating-only reviews: {$qualityCounts['rating_only_total']} (correctly Low rating: {$qualityCounts['rating_only_low_rating']})");
        $this->info("Generic actions: {$qualityCounts['generic_action_total']}");
        $this->info("Public reply allowed: {$qualityCounts['public_reply_allowed_true']} / blocked: {$qualityCounts['public_reply_allowed_false']}");
        $this->info("AI drafts enabled: {$qualityCounts['ai_drafts_enabled']} / disabled: {$qualityCounts['ai_drafts_disabled']}");
        $this->info("Stale triage replaced: {$qualityCounts['stale_replaced']}");

        if ($qualityCounts['biggest_risk_counts'] !== []) {
            $this->info('Biggest risk breakdown: '.json_encode($qualityCounts['biggest_risk_counts']));
        }

        if ($qualityCounts['severity_counts'] !== []) {
            $this->info('Severity breakdown: '.json_encode($qualityCounts['severity_counts']));
        }
        $this->info('');
        $this->info('Export hint: php artisan greplio:export-risk-alert-triage --tenant='.($tenantId ?? '{id}').' --format=jsonl');

        return self::SUCCESS;
    }
}
