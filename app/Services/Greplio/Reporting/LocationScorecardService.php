<?php

namespace App\Services\Greplio\Reporting;

use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\LocationScoreRiskLevel;
use App\Constants\ReputationTaskStatus;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewRequestAssetStatus;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Models\AlertNotificationDelivery;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantPermissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class LocationScorecardService
{
    public function __construct(
        private LocationAccessService $locationAccessService,
        private TenantPermissionService $tenantPermissionService,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws AuthorizationException
     */
    public function scorecardForLocation(Tenant $tenant, Location $location, User $user): array
    {
        if ((int) $location->tenant_id !== (int) $tenant->id || ! $this->locationAccessService->canAccessLocation($user, $tenant, $location)) {
            throw new AuthorizationException;
        }

        $metrics = $this->metrics($tenant, $location);
        $scoreParts = $this->scoreParts($metrics);
        $score = max(0, min(100, (int) round(array_sum($scoreParts) / max(1, count($scoreParts)))));

        return [
            'location_id' => $location->id,
            'location_name' => $location->name,
            'score' => $score,
            'risk_level' => $this->riskLevel($score),
            'health_label' => $this->healthLabel($score),
            'metrics' => $metrics,
            'score_parts' => $scoreParts,
            'recommended_actions' => $this->recommendedActions($metrics),
            'action_url' => $this->locationActionUrl($tenant, $location, $user),
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function scorecardsForAccessibleLocations(Tenant $tenant, User $user): Collection
    {
        $locationIds = $this->locationAccessService->accessibleLocationIds($user, $tenant);

        if ($locationIds->isEmpty()) {
            return collect();
        }

        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->orderBy('name')
            ->get()
            ->map(fn (Location $location): array => $this->scorecardForLocation($tenant, $location, $user));
    }

    /**
     * @return array<string, int|float|bool|string|null>
     */
    private function metrics(Tenant $tenant, Location $location): array
    {
        $cutoff = now()->subDays(30);
        $reviews = Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id);
        $latestSync = BusinessProfileSyncRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->latest('started_at')
            ->first();
        $latestSnapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();
        $reviewAverage = (clone $reviews)->avg('rating');
        $reviewCount = (clone $reviews)->count();
        $publicRating = $latestSnapshot?->rating;
        $publicReviewCount = $latestSnapshot?->review_count;

        return [
            'average_rating' => round((float) ($publicRating ?? $reviewAverage ?? 0), 2),
            'review_count' => $reviewCount,
            'review_volume' => $publicReviewCount ?? $reviewCount,
            'current_public_rating' => $publicRating,
            'public_review_count' => $publicReviewCount,
            'total_photos' => $latestSnapshot?->total_photos,
            'new_reviews_30d' => (clone $reviews)->where('created_at', '>=', $cutoff)->count(),
            'low_rating_reviews_30d' => (clone $reviews)->where('created_at', '>=', $cutoff)->where('rating', '<=', 2)->count(),
            'unanswered_reviews' => (clone $reviews)->where('is_answered', false)->count(),
            'risky_reviews_open' => ReviewRiskAlert::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('status', ReviewRiskAlertStatus::OPEN)
                ->count(),
            'reply_drafts_pending_approval' => ReviewReplyDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
                ->count(),
            'review_requests_sent_30d' => ReviewRequestCampaignRecipient::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('status', ReviewRequestRecipientStatus::SENT)
                ->where('sent_at', '>=', $cutoff)
                ->count(),
            'qr_asset_exists' => ReviewRequestAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->where('status', ReviewRequestAssetStatus::ACTIVE)
                ->exists(),
            'open_tasks' => $this->taskQuery($tenant, $location)
                ->whereIn('status', [ReputationTaskStatus::OPEN, ReputationTaskStatus::IN_PROGRESS, ReputationTaskStatus::OVERDUE])
                ->count(),
            'overdue_tasks' => $this->taskQuery($tenant, $location)
                ->where(fn (Builder $query): Builder => $query
                    ->where('status', ReputationTaskStatus::OVERDUE)
                    ->orWhere(fn (Builder $query): Builder => $query
                        ->whereNull('completed_at')
                        ->whereNot('status', ReputationTaskStatus::COMPLETED)
                        ->where('due_at', '<', now())))
                ->count(),
            'escalated_tasks' => $this->taskQuery($tenant, $location)
                ->where('metadata->escalated', true)
                ->count(),
            'completed_tasks_30d' => $this->taskQuery($tenant, $location)
                ->where('status', ReputationTaskStatus::COMPLETED)
                ->where('completed_at', '>=', $cutoff)
                ->count(),
            'notification_delivery_failures_30d' => AlertNotificationDelivery::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', AlertNotificationDeliveryStatus::FAILED)
                ->where('created_at', '>=', $cutoff)
                ->whereHas('alert', fn (Builder $query): Builder => $query
                    ->where('tenant_id', $tenant->id)
                    ->where('location_id', $location->id))
                ->count(),
            'profile_identity_connected' => ExternalLocationIdentity::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->exists(),
            'profile_sync_status' => $latestSync?->status ?? ($latestSnapshot === null ? null : 'snapshot'),
            'profile_last_synced_at' => $this->profileLastSyncedAt($latestSync, $latestSnapshot),
        ];
    }

    private function taskQuery(Tenant $tenant, Location $location): Builder
    {
        return ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id);
    }

    private function profileLastSyncedAt(?BusinessProfileSyncRun $syncRun, ?BusinessProfileSnapshot $snapshot): ?string
    {
        $lastSyncedAt = collect([$syncRun?->finished_at, $syncRun?->started_at, $snapshot?->synced_at])
            ->filter()
            ->sortDesc()
            ->first();

        return $lastSyncedAt instanceof Carbon ? $lastSyncedAt->toDateTimeString() : null;
    }

    /**
     * @param  array<string, int|float|bool|string|null>  $metrics
     * @return array<string, int>
     */
    private function scoreParts(array $metrics): array
    {
        $reviewCount = (int) $metrics['review_count'];

        // Six equal health pillars keep the score explainable: rating, responses, risk, tasks, review growth, and profile readiness.
        return [
            'rating_health' => $reviewCount === 0 ? 50 : (int) round(((float) $metrics['average_rating'] / 5) * 100),
            'response_health' => max(0, 100 - min(100, ((int) $metrics['unanswered_reviews'] * 10) + ((int) $metrics['reply_drafts_pending_approval'] * 5))),
            'risk_health' => max(0, 100 - min(100, ((int) $metrics['risky_reviews_open'] * 20) + ((int) $metrics['low_rating_reviews_30d'] * 10))),
            'task_health' => max(0, 100 - min(100, ((int) $metrics['overdue_tasks'] * 25) + ((int) $metrics['escalated_tasks'] * 15) + ((int) $metrics['open_tasks'] * 5))),
            'review_growth_health' => (int) $metrics['new_reviews_30d'] > 0 ? 100 : ($reviewCount > 0 ? 60 : 30),
            'profile_health' => (bool) $metrics['profile_identity_connected'] || $metrics['profile_last_synced_at'] !== null ? 100 : 40,
        ];
    }

    private function riskLevel(int $score): string
    {
        if ($score >= 80) {
            return LocationScoreRiskLevel::LOW;
        }

        if ($score >= 60) {
            return LocationScoreRiskLevel::MEDIUM;
        }

        return LocationScoreRiskLevel::HIGH;
    }

    private function healthLabel(int $score): string
    {
        if ($score >= 80) {
            return 'Healthy';
        }

        if ($score >= 60) {
            return 'Watch';
        }

        return 'At Risk';
    }

    /**
     * @param  array<string, int|float|bool|string|null>  $metrics
     * @return array<int, string>
     */
    private function recommendedActions(array $metrics): array
    {
        $actions = [];

        if ((int) $metrics['risky_reviews_open'] > 0) {
            $actions[] = __('Triage open risk alerts.');
        }

        if ((int) $metrics['unanswered_reviews'] > 0) {
            $actions[] = __('Reply to unanswered reviews.');
        }

        if ((int) $metrics['overdue_tasks'] > 0 || (int) $metrics['escalated_tasks'] > 0) {
            $actions[] = __('Resolve overdue or escalated tasks.');
        }

        if ((int) $metrics['new_reviews_30d'] === 0) {
            $actions[] = __('Increase review growth activity.');
        }

        if (! (bool) $metrics['profile_identity_connected']) {
            $actions[] = __('Connect the Business Profile identity.');
        }

        return $actions === [] ? [__('Maintain current reputation operations.')] : $actions;
    }

    private function locationActionUrl(Tenant $tenant, Location $location, User $user): ?string
    {
        if (! $this->tenantPermissionService->tenantUserHasPermissionTo($tenant, $user, TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS)) {
            return null;
        }

        if (! $this->locationAccessService->canAccessLocation($user, $tenant, $location)) {
            return null;
        }

        return LocationResource::getUrl('edit', ['record' => $location], true, 'dashboard', tenant: $tenant);
    }
}
