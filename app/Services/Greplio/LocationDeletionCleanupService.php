<?php

namespace App\Services\Greplio;

use App\Models\AlertNotificationDelivery;
use App\Models\BusinessProfileSnapshot;
use App\Models\BusinessProfileSyncRun;
use App\Models\ExternalLocationIdentity;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationGrowthPlan;
use App\Models\LocationMonitoringSetting;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoProviderTask;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSeoSuggestionEvent;
use App\Models\ProviderRawPayload;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewAnalysisSource;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewReplyDraftEvent;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewReportabilityEvent;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestTemplate;
use App\Models\ReviewRiskAlert;
use App\Models\ReviewSyncRun;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class LocationDeletionCleanupService
{
    public function cleanup(Location $location): void
    {
        DB::transaction(function () use ($location): void {
            $tenantId = (int) $location->tenant_id;
            $locationId = (int) $location->id;
            $reviewIds = Review::query()
                ->where('tenant_id', $tenantId)
                ->where('location_id', $locationId)
                ->pluck('id');
            $reviewRiskAlertIds = ReviewRiskAlert::query()->where('tenant_id', $tenantId)->where('location_id', $locationId)->pluck('id');
            $reviewReplyDraftIds = ReviewReplyDraft::query()->where('tenant_id', $tenantId)->where('location_id', $locationId)->pluck('id');
            $reviewSyncRunIds = ReviewSyncRun::query()->where('tenant_id', $tenantId)->where('location_id', $locationId)->pluck('id');
            $businessProfileSyncRunIds = BusinessProfileSyncRun::query()->where('tenant_id', $tenantId)->where('location_id', $locationId)->pluck('id');
            $businessProfileSnapshotIds = BusinessProfileSnapshot::query()->where('tenant_id', $tenantId)->where('location_id', $locationId)->pluck('id');
            $reputationTaskIds = ReputationTask::query()->where('tenant_id', $tenantId)->where('location_id', $locationId)->pluck('id');

            $this->deleteAlerts(
                $tenantId,
                $locationId,
                $reviewIds->all(),
                $reviewRiskAlertIds->all(),
                $reviewReplyDraftIds->all(),
                $reviewSyncRunIds->all(),
                $businessProfileSyncRunIds->all(),
                $businessProfileSnapshotIds->all(),
                $reputationTaskIds->all(),
            );

            $this->deleteForLocation(AlertNotificationDelivery::class, $tenantId, $locationId, 'alert.location_id');
            $this->deleteForLocation(ReviewReportabilityEvent::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewReportabilityAnalysis::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewReplyDraftEvent::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewReplyDraft::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewRiskAlert::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewAnalysisResult::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewAnalysisSource::class, $tenantId, $locationId);

            $this->deleteForLocation(ReviewRequestCampaignRecipient::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewRequestCampaign::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewRequestRecipient::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewRequestTemplate::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewRequestAsset::class, $tenantId, $locationId);

            $this->deleteForLocation(LocationSeoSuggestionEvent::class, $tenantId, $locationId);
            $this->deleteForLocation(LocationSeoSuggestion::class, $tenantId, $locationId);
            $this->deleteForLocation(LocationGrowthPlan::class, $tenantId, $locationId);
            $this->deleteForLocation(LocationSeoEventOpportunity::class, $tenantId, $locationId);
            $this->deleteForLocation(LocationBusinessPost::class, $tenantId, $locationId);
            $this->deleteForLocation(LocationSeoSnapshot::class, $tenantId, $locationId);
            $this->deleteForLocation(LocationSeoProviderTask::class, $tenantId, $locationId);

            $this->deleteForLocation(ReputationTask::class, $tenantId, $locationId);
            $this->deleteForLocation(BusinessProfileSyncRun::class, $tenantId, $locationId);
            $this->deleteForLocation(BusinessProfileSnapshot::class, $tenantId, $locationId);
            $this->deleteForLocation(ReviewSyncRun::class, $tenantId, $locationId);
            $this->deleteForLocation(Review::class, $tenantId, $locationId);
            $this->deleteForLocation(ProviderRawPayload::class, $tenantId, $locationId);
            $this->deleteForLocation(LocationMonitoringSetting::class, $tenantId, $locationId);
            $this->deleteForLocation(ExternalLocationIdentity::class, $tenantId, $locationId);
        });
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function deleteForLocation(string $modelClass, int $tenantId, int $locationId, string $locationColumn = 'location_id'): void
    {
        $query = $modelClass::query()->where('tenant_id', $tenantId);

        if (str_contains($locationColumn, '.')) {
            [$relation, $column] = explode('.', $locationColumn, 2);
            $query->whereHas($relation, fn ($query) => $query->where($column, $locationId));
        } else {
            $query->where($locationColumn, $locationId);
        }

        $query->delete();
    }

    /**
     * @param  array<int, int>  $reviewIds
     */
    private function deleteAlerts(
        int $tenantId,
        int $locationId,
        array $reviewIds,
        array $reviewRiskAlertIds,
        array $reviewReplyDraftIds,
        array $reviewSyncRunIds,
        array $businessProfileSyncRunIds,
        array $businessProfileSnapshotIds,
        array $reputationTaskIds,
    ): void {
        GreplioAlert::query()
            ->where('tenant_id', $tenantId)
            ->where(function ($query) use ($locationId, $reviewIds, $reviewRiskAlertIds, $reviewReplyDraftIds, $reviewSyncRunIds, $businessProfileSyncRunIds, $businessProfileSnapshotIds, $reputationTaskIds): void {
                $query->where('location_id', $locationId);

                if ($reviewIds !== []) {
                    $query->orWhereIn('review_id', $reviewIds);
                }

                if ($reviewRiskAlertIds !== []) {
                    $query->orWhereIn('review_risk_alert_id', $reviewRiskAlertIds);
                }

                if ($reviewReplyDraftIds !== []) {
                    $query->orWhereIn('review_reply_draft_id', $reviewReplyDraftIds);
                }

                if ($reviewSyncRunIds !== []) {
                    $query->orWhereIn('review_sync_run_id', $reviewSyncRunIds);
                }

                if ($businessProfileSyncRunIds !== []) {
                    $query->orWhereIn('business_profile_sync_run_id', $businessProfileSyncRunIds);
                }

                if ($businessProfileSnapshotIds !== []) {
                    $query->orWhereIn('business_profile_snapshot_id', $businessProfileSnapshotIds);
                }

                if ($reputationTaskIds !== []) {
                    $query->orWhereIn('reputation_task_id', $reputationTaskIds);
                }
            })
            ->delete();
    }
}
