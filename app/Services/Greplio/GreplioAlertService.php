<?php

namespace App\Services\Greplio;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Constants\LocationScoreRiskLevel;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewSyncStatus;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationMonitoringSetting;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use App\Models\Tenant;
use Illuminate\Support\Arr;

class GreplioAlertService
{
    public function __construct(
        private LocationScorecardService $locationScorecardService,
        private AlertNotificationDispatcherService $alertNotificationDispatcherService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createAlert(Tenant $tenant, ?Location $location, string $alertType, string $alertKey, array $data): GreplioAlert
    {
        if ($location !== null && $location->tenant_id !== $tenant->id) {
            throw new \InvalidArgumentException('Alert location must belong to the tenant.');
        }

        $alert = GreplioAlert::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'alert_key' => $alertKey,
        ], array_merge([
            'location_id' => $location?->id,
            'alert_type' => $alertType,
            'status' => GreplioAlertStatus::PENDING,
            'severity' => GreplioAlertSeverity::INFO,
            'title' => str($alertType)->headline()->toString(),
        ], $data));

        if ($alert->wasRecentlyCreated) {
            $this->alertNotificationDispatcherService->dispatchAlert($alert);
        }

        return $alert;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function createCustomAlert(Tenant $tenant, ?Location $location, string $customKey, string $title, ?string $message = null, array $metadata = []): GreplioAlert
    {
        return $this->createAlert($tenant, $location, GreplioAlertType::CUSTOM, 'custom:'.$customKey, [
            'custom_key' => $customKey,
            'title' => $title,
            'message' => $message,
            'metadata' => $metadata,
        ]);
    }

    public function acknowledge(Tenant $tenant, GreplioAlert $alert): GreplioAlert
    {
        $this->ensureAlertBelongsToTenant($tenant, $alert);

        $alert->update([
            'status' => GreplioAlertStatus::ACKNOWLEDGED,
            'acknowledged_at' => now(),
        ]);

        return $alert->refresh();
    }

    public function resolve(Tenant $tenant, GreplioAlert $alert): GreplioAlert
    {
        $this->ensureAlertBelongsToTenant($tenant, $alert);

        $alert->update([
            'status' => GreplioAlertStatus::RESOLVED,
            'resolved_at' => now(),
        ]);

        return $alert->refresh();
    }

    public function dismiss(Tenant $tenant, GreplioAlert $alert): GreplioAlert
    {
        $this->ensureAlertBelongsToTenant($tenant, $alert);

        $alert->update([
            'status' => GreplioAlertStatus::DISMISSED,
            'dismissed_at' => now(),
        ]);

        return $alert->refresh();
    }

    /**
     * @return array<int, GreplioAlert>
     */
    public function generateAlertsFromReview(Review $review, bool $isNewReview = true): array
    {
        $review->loadMissing('tenant', 'location');
        $settings = $this->settingsForLocation($review->location);
        $alerts = [];

        if ($isNewReview && $this->newReviewAlertsEnabled($settings)) {
            $alerts[] = $this->createAlert($review->tenant, $review->location, GreplioAlertType::NEW_REVIEW_DETECTED, 'review:new:'.$review->id, [
                'review_id' => $review->id,
                'severity' => GreplioAlertSeverity::INFO,
                'title' => 'New review detected',
                'message' => $this->reviewMessage($review),
                'metadata' => [
                    'rating' => $review->rating,
                    'reviewer_name' => $review->reviewer_name,
                ],
            ]);
        }

        if ((int) $review->rating <= 2) {
            $alerts[] = $this->createAlert($review->tenant, $review->location, GreplioAlertType::NEGATIVE_REVIEW_DETECTED, 'review:negative:'.$review->id, [
                'review_id' => $review->id,
                'severity' => GreplioAlertSeverity::WARNING,
                'title' => 'Negative review detected',
                'message' => $this->reviewMessage($review),
                'metadata' => [
                    'rating' => $review->rating,
                ],
            ]);
        }

        if ($review->is_risky && $settings->alert_on_new_risky_reviews_enabled) {
            $alerts[] = $this->createAlert($review->tenant, $review->location, GreplioAlertType::RISKY_REVIEW_DETECTED, 'review:risky:'.$review->id, [
                'review_id' => $review->id,
                'severity' => GreplioAlertSeverity::CRITICAL,
                'title' => 'Risky review detected',
                'message' => $this->reviewMessage($review),
                'metadata' => [
                    'risk_score' => $review->risk_score,
                ],
            ]);
        }

        return array_values(array_filter($alerts));
    }

    public function generateAlertFromReviewRiskAlert(ReviewRiskAlert $riskAlert): ?GreplioAlert
    {
        $riskAlert->loadMissing('tenant', 'location', 'review');
        $settings = $this->settingsForLocation($riskAlert->location);

        if (! $settings->alert_on_new_risky_reviews_enabled) {
            return null;
        }

        return $this->createAlert($riskAlert->tenant, $riskAlert->location, GreplioAlertType::RISKY_REVIEW_DETECTED, 'risk-alert:'.$riskAlert->id, [
            'review_id' => $riskAlert->review_id,
            'review_risk_alert_id' => $riskAlert->id,
            'severity' => GreplioAlertSeverity::CRITICAL,
            'title' => 'Review risk alert detected',
            'message' => 'A review matched a reputation risk rule.',
            'metadata' => [
                'category' => $riskAlert->category,
                'matched_keyword' => $riskAlert->matched_keyword,
                'risk_score' => $riskAlert->risk_score,
            ],
        ]);
    }

    public function generateAlertFromReplyDraft(ReviewReplyDraft $draft): ?GreplioAlert
    {
        if ($draft->status !== ReviewReplyDraftStatus::NEEDS_APPROVAL) {
            return null;
        }

        $draft->loadMissing('tenant', 'location');

        return $this->createAlert($draft->tenant, $draft->location, GreplioAlertType::REPLY_DRAFT_NEEDS_APPROVAL, 'reply-draft:needs-approval:'.$draft->id, [
            'review_id' => $draft->review_id,
            'review_reply_draft_id' => $draft->id,
            'severity' => GreplioAlertSeverity::INFO,
            'title' => 'Reply draft needs approval',
            'message' => 'A review reply draft is waiting for approval.',
        ]);
    }

    public function generateAlertFromUnansweredReview(Review $review): ?GreplioAlert
    {
        $review->loadMissing('tenant', 'location');
        $settings = $this->settingsForLocation($review->location);
        $reviewedAt = $review->reviewed_at ?? $review->created_at;

        if ($review->is_answered || $reviewedAt === null || $reviewedAt->gt(now()->subHours($settings->alert_on_unanswered_reviews_after_hours))) {
            return null;
        }

        return $this->createAlert($review->tenant, $review->location, GreplioAlertType::UNANSWERED_REVIEW_THRESHOLD_EXCEEDED, 'review:unanswered-threshold:'.$review->id, [
            'review_id' => $review->id,
            'severity' => GreplioAlertSeverity::WARNING,
            'title' => 'Unanswered review threshold exceeded',
            'message' => 'A review has been unanswered past the configured threshold.',
            'metadata' => [
                'threshold_hours' => $settings->alert_on_unanswered_reviews_after_hours,
            ],
        ]);
    }

    public function generateAlertFromReviewSyncRun(ReviewSyncRun $syncRun): ?GreplioAlert
    {
        if ($syncRun->status !== ReviewSyncStatus::FAILED) {
            return null;
        }

        $syncRun->loadMissing('tenant', 'location');

        return $this->createAlert($syncRun->tenant, $syncRun->location, GreplioAlertType::REVIEW_SYNC_FAILED, 'review-sync:failed:'.$syncRun->id, [
            'review_sync_run_id' => $syncRun->id,
            'severity' => GreplioAlertSeverity::CRITICAL,
            'title' => 'Review sync failed',
            'message' => $this->safeMessage($syncRun->error_message),
        ]);
    }

    public function generateAlertFromBusinessProfileSyncRun(BusinessProfileSyncRun $syncRun): ?GreplioAlert
    {
        if ($syncRun->status !== ReviewSyncStatus::FAILED) {
            return null;
        }

        $syncRun->loadMissing('tenant', 'location');

        return $this->createAlert($syncRun->tenant, $syncRun->location, GreplioAlertType::BUSINESS_PROFILE_SYNC_FAILED, 'business-profile-sync:failed:'.$syncRun->id, [
            'business_profile_sync_run_id' => $syncRun->id,
            'severity' => GreplioAlertSeverity::CRITICAL,
            'title' => 'Business profile sync failed',
            'message' => $this->safeMessage($syncRun->error_message),
        ]);
    }

    /**
     * @return array<int, GreplioAlert>
     */
    public function generateAlertsFromBusinessProfileSnapshot(BusinessProfileSnapshot $snapshot): array
    {
        $snapshot->loadMissing('tenant', 'location');
        $alerts = [];
        $previousSnapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $snapshot->tenant_id)
            ->where('location_id', $snapshot->location_id)
            ->whereKeyNot($snapshot->id)
            ->latest('synced_at')
            ->latest('id')
            ->first();

        if ($previousSnapshot !== null && $this->profileChanged($previousSnapshot, $snapshot)) {
            $alerts[] = $this->createAlert($snapshot->tenant, $snapshot->location, GreplioAlertType::BUSINESS_PROFILE_CHANGED, 'business-profile:changed:'.$snapshot->id, [
                'business_profile_snapshot_id' => $snapshot->id,
                'severity' => GreplioAlertSeverity::INFO,
                'title' => 'Business profile changed',
                'message' => 'Public business profile details changed since the previous snapshot.',
            ]);
        }

        if ($previousSnapshot?->rating !== null && $snapshot->rating !== null && $previousSnapshot->rating - $snapshot->rating >= 0.3) {
            $alerts[] = $this->createAlert($snapshot->tenant, $snapshot->location, GreplioAlertType::RATING_DROP_DETECTED, 'business-profile:rating-drop:'.$snapshot->id, [
                'business_profile_snapshot_id' => $snapshot->id,
                'severity' => GreplioAlertSeverity::WARNING,
                'title' => 'Rating drop detected',
                'message' => 'Public rating dropped since the previous business profile snapshot.',
                'metadata' => [
                    'previous_rating' => $previousSnapshot->rating,
                    'current_rating' => $snapshot->rating,
                ],
            ]);
        }

        if ($snapshot->rating !== null && $snapshot->rating < 3.5) {
            $alerts[] = $this->createAlert($snapshot->tenant, $snapshot->location, GreplioAlertType::LOW_AVERAGE_RATING, 'business-profile:low-rating:'.$snapshot->location_id, [
                'business_profile_snapshot_id' => $snapshot->id,
                'severity' => GreplioAlertSeverity::WARNING,
                'title' => 'Low average rating',
                'message' => 'Public average rating is below the monitoring threshold.',
                'metadata' => [
                    'rating' => $snapshot->rating,
                ],
            ]);
        }

        if (blank($snapshot->website)) {
            $alerts[] = $this->profileAlert($snapshot, GreplioAlertType::PROFILE_MISSING_WEBSITE, 'missing-website', 'Business profile is missing website');
        }

        if (blank($snapshot->phone)) {
            $alerts[] = $this->profileAlert($snapshot, GreplioAlertType::PROFILE_MISSING_PHONE, 'missing-phone', 'Business profile is missing phone');
        }

        if (blank($snapshot->work_hours)) {
            $alerts[] = $this->profileAlert($snapshot, GreplioAlertType::PROFILE_MISSING_HOURS, 'missing-hours', 'Business profile is missing hours');
        }

        if (($snapshot->total_photos ?? 0) < 5) {
            $alerts[] = $this->profileAlert($snapshot, GreplioAlertType::PROFILE_LOW_PHOTO_COUNT, 'low-photo-count', 'Business profile has a low photo count');
        }

        if ($snapshot->synced_at === null || $snapshot->synced_at->lt(now()->subDays(14))) {
            $alerts[] = $this->profileAlert($snapshot, GreplioAlertType::STALE_BUSINESS_PROFILE, 'stale', 'Business profile snapshot is stale');
        }

        return $alerts;
    }

    private function profileChanged(BusinessProfileSnapshot $previousSnapshot, BusinessProfileSnapshot $snapshot): bool
    {
        foreach (['business_name', 'primary_category', 'address', 'phone', 'website', 'work_hours', 'description'] as $field) {
            if ($previousSnapshot->{$field} !== $snapshot->{$field}) {
                return true;
            }
        }

        return false;
    }

    public function generateAlertFromReputationTask(ReputationTask $task, bool $force = false): ?GreplioAlert
    {
        $isOverdue = $task->status === ReputationTaskStatus::OVERDUE || ($task->due_at !== null && $task->due_at->isPast());

        if (! $force && ! $isOverdue) {
            return null;
        }

        $task->loadMissing('tenant', 'location');

        return $this->createAlert($task->tenant, $task->location, GreplioAlertType::TASK_OVERDUE, 'task:overdue:'.$task->id, [
            'reputation_task_id' => $task->id,
            'severity' => (bool) ($task->metadata['escalated'] ?? false) ? GreplioAlertSeverity::CRITICAL : GreplioAlertSeverity::WARNING,
            'title' => $isOverdue ? 'Reputation task overdue' : 'Reputation task reminder',
            'message' => $task->title,
        ]);
    }

    public function generateAlertFromLocationScorecard(Location $location): ?GreplioAlert
    {
        $scorecard = $this->locationScorecardService->scorecardForLocation($location);

        if ($scorecard['risk_level'] !== LocationScoreRiskLevel::HIGH) {
            return null;
        }

        $location->loadMissing('tenant');

        return $this->createAlert($location->tenant, $location, GreplioAlertType::LOCATION_SCORE_HIGH_RISK, 'location-score:high-risk:'.$location->id, [
            'severity' => GreplioAlertSeverity::CRITICAL,
            'title' => 'Location score is high risk',
            'message' => 'This location has a high-risk reputation score.',
            'metadata' => [
                'score' => $scorecard['score'],
                'metrics' => $scorecard['metrics'],
            ],
        ]);
    }

    public function generateNoNewReviewsAlert(Location $location, int $days = 30): ?GreplioAlert
    {
        $settings = $this->settingsForLocation($location);

        if (! $settings->reviews_monitoring_enabled) {
            return null;
        }

        $hasRecentReview = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('created_at', '>=', now()->subDays($days))
            ->exists();

        if ($hasRecentReview) {
            return null;
        }

        $location->loadMissing('tenant');

        return $this->createAlert($location->tenant, $location, GreplioAlertType::NO_NEW_REVIEWS_DETECTED, 'reviews:none-detected:'.$location->id.':'.$days, [
            'severity' => GreplioAlertSeverity::WARNING,
            'title' => 'No new reviews detected',
            'message' => 'No new reviews were detected for the configured monitoring period.',
            'metadata' => [
                'days' => $days,
            ],
        ]);
    }

    private function profileAlert(BusinessProfileSnapshot $snapshot, string $type, string $key, string $title): GreplioAlert
    {
        return $this->createAlert($snapshot->tenant, $snapshot->location, $type, 'business-profile:'.$key.':'.$snapshot->location_id, [
            'business_profile_snapshot_id' => $snapshot->id,
            'severity' => GreplioAlertSeverity::WARNING,
            'title' => $title,
            'message' => $title.'.',
            'metadata' => [
                'synced_at' => $snapshot->synced_at?->toISOString(),
                'total_photos' => $snapshot->total_photos,
            ],
        ]);
    }

    private function settingsForLocation(Location $location): LocationMonitoringSetting
    {
        $setting = LocationMonitoringSetting::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();

        return $setting ?? new LocationMonitoringSetting([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
        ]);
    }

    private function newReviewAlertsEnabled(LocationMonitoringSetting $settings): bool
    {
        return $settings->new_review_alerts_enabled ?? true;
    }

    private function reviewMessage(Review $review): string
    {
        return trim(sprintf(
            '%s left a %d-star review.',
            $review->reviewer_name ?: 'A customer',
            $review->rating,
        ));
    }

    private function ensureAlertBelongsToTenant(Tenant $tenant, GreplioAlert $alert): void
    {
        if ($alert->tenant_id !== $tenant->id) {
            throw new \InvalidArgumentException('Alert must belong to the tenant.');
        }
    }

    private function safeMessage(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        foreach ($this->configuredSecretValues() as $secretValue) {
            $message = str_replace($secretValue, '[redacted]', $message);
        }

        return $message;
    }

    /**
     * @return array<int, string>
     */
    private function configuredSecretValues(): array
    {
        return collect(Arr::dot(config('services')))
            ->filter(fn (mixed $value, string $key): bool => is_string($value)
                && filled($value)
                && strlen($value) >= 4
                && str($key)->contains(['key', 'secret', 'password', 'token', 'login']))
            ->values()
            ->all();
    }
}
