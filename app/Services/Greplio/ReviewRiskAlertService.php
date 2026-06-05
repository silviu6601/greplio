<?php

namespace App\Services\Greplio;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReputationTaskType;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\ReviewRiskCategory;
use App\Constants\ReviewRiskSeverity;
use App\Models\GreplioAlert;
use App\Models\ReputationTask;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRiskAlert;

class ReviewRiskAlertService
{
    public function __construct(
        private GreplioAlertService $greplioAlertService
    ) {}

    /**
     * @return array{alert: ReviewRiskAlert|null, created: bool, updated: bool, skipped: bool, reason: string|null}
     */
    public function process(ReviewAnalysisResult $analysisResult, bool $force = false): array
    {
        $analysisResult->loadMissing(['review', 'tenant', 'location']);

        if (! $this->shouldCreateAlert($analysisResult)) {
            return $this->result(null, skipped: true, reason: 'not_actionable');
        }

        $this->ensureTenantConsistency($analysisResult);

        $alertKey = $this->alertKey($analysisResult);
        $existingAlert = ReviewRiskAlert::query()
            ->where('tenant_id', $analysisResult->tenant_id)
            ->where('review_id', $analysisResult->review_id)
            ->where('alert_key', $alertKey)
            ->first();

        if ($existingAlert !== null && $existingAlert->status === ReviewRiskAlertStatus::RESOLVED && ! $force) {
            return $this->result($existingAlert, skipped: true, reason: 'resolved');
        }

        $attributes = $this->alertAttributes($analysisResult);
        $created = false;
        $updated = false;

        if ($existingAlert === null) {
            $alert = ReviewRiskAlert::query()->create(array_merge([
                'tenant_id' => $analysisResult->tenant_id,
                'location_id' => $analysisResult->location_id,
                'review_id' => $analysisResult->review_id,
                'alert_key' => $alertKey,
                'status' => ReviewRiskAlertStatus::OPEN,
            ], $attributes));
            $created = true;
        } else {
            $alert = $existingAlert;
            $alert->fill(array_merge($attributes, [
                'status' => $force && $alert->status === ReviewRiskAlertStatus::RESOLVED
                    ? ReviewRiskAlertStatus::OPEN
                    : $alert->status,
                'resolved_at' => $force && $alert->status === ReviewRiskAlertStatus::RESOLVED
                    ? null
                    : $alert->resolved_at,
            ]));
            $updated = $alert->isDirty();
            $alert->save();
        }

        $this->createOrUpdateReputationTask($analysisResult, $alert);
        $this->createOrUpdateGreplioAlert($analysisResult, $alert, $created, $force);

        return $this->result($alert->refresh(), created: $created, updated: $updated);
    }

    public function shouldCreateAlert(ReviewAnalysisResult $analysisResult): bool
    {
        $riskLevel = (string) $analysisResult->risk_level;

        return in_array($riskLevel, ['high', 'critical'], true)
            || (int) $analysisResult->risk_score >= 60
            || $analysisResult->recommended_action === 'escalate_to_manager'
            || ($analysisResult->reply_needed && in_array($riskLevel, ['medium', 'high', 'critical'], true));
    }

    private function alertKey(ReviewAnalysisResult $analysisResult): string
    {
        return 'analysis:'.$analysisResult->analysis_version;
    }

    /**
     * @return array<string, mixed>
     */
    private function alertAttributes(ReviewAnalysisResult $analysisResult): array
    {
        return [
            'review_analysis_result_id' => $analysisResult->id,
            'category' => ReviewRiskCategory::REVIEW_INTELLIGENCE,
            'matched_keyword' => null,
            'severity' => $this->severity($analysisResult),
            'risk_score' => (int) $analysisResult->risk_score,
            'risk_level' => $analysisResult->risk_level,
            'sentiment' => $analysisResult->sentiment,
            'topics' => $analysisResult->topics ?? [],
            'complaint_categories' => $analysisResult->complaint_categories ?? [],
            'recommended_action' => $analysisResult->recommended_action,
            'summary' => $analysisResult->summary,
            'detected_at' => $analysisResult->analyzed_at ?? now(),
            'metadata' => [
                'source' => 'review_analysis_result',
                'review_analysis_result_id' => $analysisResult->id,
                'analysis_version' => $analysisResult->analysis_version,
                'reply_needed' => (bool) $analysisResult->reply_needed,
                'owner_reply_quality' => $analysisResult->owner_reply_quality,
                'detected_language' => $analysisResult->detected_language,
            ],
        ];
    }

    private function severity(ReviewAnalysisResult $analysisResult): string
    {
        return match ($analysisResult->risk_level) {
            'critical' => ReviewRiskSeverity::CRITICAL,
            'high' => ReviewRiskSeverity::HIGH,
            default => ReviewRiskSeverity::MEDIUM,
        };
    }

    private function createOrUpdateReputationTask(ReviewAnalysisResult $analysisResult, ReviewRiskAlert $riskAlert): ReputationTask
    {
        $sourceKey = $this->taskSourceKey($analysisResult);
        $attributes = [
            'task_type' => ReputationTaskType::REVIEW_RISK_ALERTS,
            'title' => $this->taskTitle($analysisResult),
            'description' => $analysisResult->summary,
            'source' => 'review_risk_alert',
            'metadata' => [
                'review_id' => $analysisResult->review_id,
                'review_risk_alert_id' => $riskAlert->id,
                'review_analysis_result_id' => $analysisResult->id,
                'risk_level' => $analysisResult->risk_level,
                'risk_score' => $analysisResult->risk_score,
                'recommended_action' => $analysisResult->recommended_action,
            ],
        ];

        $task = ReputationTask::query()
            ->where('tenant_id', $analysisResult->tenant_id)
            ->where('location_id', $analysisResult->location_id)
            ->where('source_key', $sourceKey)
            ->first();

        if ($task === null) {
            return ReputationTask::query()->create(array_merge([
                'tenant_id' => $analysisResult->tenant_id,
                'location_id' => $analysisResult->location_id,
                'source_key' => $sourceKey,
                'status' => ReputationTaskStatus::OPEN,
            ], $attributes));
        }

        if (! in_array($task->status, [ReputationTaskStatus::COMPLETED, ReputationTaskStatus::SKIPPED], true)) {
            $task->update($attributes);
        }

        return $task->refresh();
    }

    private function createOrUpdateGreplioAlert(ReviewAnalysisResult $analysisResult, ReviewRiskAlert $riskAlert, bool $riskAlertWasCreated, bool $force): ?GreplioAlert
    {
        if (! in_array($analysisResult->risk_level, ['high', 'critical'], true)) {
            return null;
        }

        $alertKey = 'review-analysis-risk:'.$analysisResult->review_id.':'.$analysisResult->analysis_version;
        $data = [
            'review_id' => $analysisResult->review_id,
            'review_risk_alert_id' => $riskAlert->id,
            'severity' => $analysisResult->risk_level === 'critical' ? GreplioAlertSeverity::CRITICAL : GreplioAlertSeverity::WARNING,
            'title' => $analysisResult->risk_level === 'critical' ? 'Critical review risk detected' : 'High review risk detected',
            'message' => $analysisResult->summary,
            'metadata' => [
                'review_analysis_result_id' => $analysisResult->id,
                'risk_score' => $analysisResult->risk_score,
                'risk_level' => $analysisResult->risk_level,
                'sentiment' => $analysisResult->sentiment,
                'topics' => $analysisResult->topics ?? [],
                'complaint_categories' => $analysisResult->complaint_categories ?? [],
                'recommended_action' => $analysisResult->recommended_action,
            ],
        ];

        $existing = GreplioAlert::query()
            ->where('tenant_id', $analysisResult->tenant_id)
            ->where('alert_key', $alertKey)
            ->first();

        if ($existing === null) {
            return $this->greplioAlertService->createAlert(
                $analysisResult->tenant,
                $analysisResult->location,
                GreplioAlertType::RISKY_REVIEW_DETECTED,
                $alertKey,
                $data,
            );
        }

        if ($existing->status !== GreplioAlertStatus::RESOLVED || $riskAlertWasCreated || $force) {
            $existing->update(array_merge($data, $force ? [
                'status' => GreplioAlertStatus::PENDING,
                'resolved_at' => null,
                'dismissed_at' => null,
            ] : []));
        }

        return $existing->refresh();
    }

    private function taskTitle(ReviewAnalysisResult $analysisResult): string
    {
        return match ($analysisResult->recommended_action) {
            'escalate_to_manager' => 'Escalate high-risk review',
            'reply_now' => 'Reply to high-risk review',
            default => 'Review reputation risk alert',
        };
    }

    private function taskSourceKey(ReviewAnalysisResult $analysisResult): string
    {
        return 'review-risk-alert:'.$analysisResult->review_id.':'.$analysisResult->analysis_version;
    }

    private function ensureTenantConsistency(ReviewAnalysisResult $analysisResult): void
    {
        if (
            $analysisResult->review === null
            || $analysisResult->tenant === null
            || $analysisResult->location === null
            || $analysisResult->review->tenant_id !== $analysisResult->tenant_id
            || $analysisResult->review->location_id !== $analysisResult->location_id
            || $analysisResult->location->tenant_id !== $analysisResult->tenant_id
        ) {
            throw new \InvalidArgumentException('Review analysis result tenant/location relationship is inconsistent.');
        }
    }

    /**
     * @return array{alert: ReviewRiskAlert|null, created: bool, updated: bool, skipped: bool, reason: string|null}
     */
    private function result(?ReviewRiskAlert $alert, bool $created = false, bool $updated = false, bool $skipped = false, ?string $reason = null): array
    {
        return [
            'alert' => $alert,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'reason' => $reason,
        ];
    }
}
