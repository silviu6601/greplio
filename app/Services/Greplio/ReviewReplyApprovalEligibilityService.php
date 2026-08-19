<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyAutomationMode;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\LocationMonitoringSetting;
use App\Models\Review;
use App\Models\ReviewProviderMapping;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Services\Greplio\BundleSocial\BundleGoogleBusinessConnectionService;
use Illuminate\Support\Str;

class ReviewReplyApprovalEligibilityService
{
    /**
     * @return array<string, mixed>
     */
    public function evaluate(Review $review): array
    {
        $review->loadMissing(['location.monitoringSetting', 'latestReportabilityAnalysis', 'replyDrafts']);

        $location = $review->location;
        $draft = $this->latestDraft($review);
        $draftText = $draft === null ? null : trim((string) $draft->draft_text);
        $connection = app(BundleGoogleBusinessConnectionService::class)->forLocation($location);
        $mapping = $this->exactMapping($review);
        $mode = $location->monitoringSetting?->review_reply_mode ?? ReviewReplyAutomationMode::MANUAL_ONLY;
        $approvalRatings = $location->monitoringSetting?->approval_required_ratings ?? LocationMonitoringSetting::APPROVAL_REQUEST_DEFAULT_STARS;
        $magicLinkRatings = $location->monitoringSetting?->magic_link_ratings ?? LocationMonitoringSetting::MAGIC_LINK_DEFAULT_STARS;
        $localOwnerReply = $this->hasLocalOwnerReply($review, $draft);
        $riskAlert = $this->hasOpenRiskAlert($review);
        $reportable = $this->isReportable($review);

        $checks = [
            'google_origin' => in_array($review->provider_slug, ['google', 'google-business-profile', 'dataforseo'], true),
            'rating_allowed' => in_array((int) $review->rating, $approvalRatings, true),
            'connection_verified' => (bool) $connection['connected'],
            'exact_mapping' => $mapping !== null,
            'approval_mode_enabled' => $mode === ReviewReplyAutomationMode::APPROVAL_REQUIRED,
            'not_published' => ! $localOwnerReply,
            'no_risk_alert' => ! $riskAlert,
            'not_reportable' => ! $reportable,
            'draft_present' => filled($draftText),
            'draft_safe' => $this->draftIsSafe($draftText),
            'draft_not_blocked' => $draft === null || ! in_array($draft->status, [
                ReviewReplyDraftStatus::REJECTED,
                ReviewReplyDraftStatus::ARCHIVED,
            ], true),
        ];

        $reasons = [];

        foreach ([
            'google_origin' => 'Review origin is not Google.',
            'rating_allowed' => 'This review rating is not configured for approval.',
            'connection_verified' => 'Google Business is not connected for this location.',
            'exact_mapping' => 'An exact Bundle review mapping is required.',
            'approval_mode_enabled' => 'Approval required mode is not enabled for this location.',
            'not_published' => 'This review already has a local owner reply or published status.',
            'no_risk_alert' => 'This review has an open risk alert and must be handled manually.',
            'not_reportable' => 'This review has a reportability flag and must be handled manually.',
            'draft_present' => 'No suggested reply exists.',
            'draft_safe' => 'Suggested reply is empty, too short, or unsafe.',
            'draft_not_blocked' => 'Suggested reply is rejected or archived.',
        ] as $key => $reason) {
            if (! $checks[$key]) {
                $reasons[] = $reason;
            }
        }

        return [
            'eligible' => $reasons === [],
            'reasons' => $reasons,
            'review_id' => $review->id,
            'location_id' => $review->location_id,
            'rating' => (int) $review->rating,
            'origin' => (string) $review->provider_slug,
            'draft_status' => $draft?->status,
            'owner_reply_status' => $localOwnerReply ? 'published' : 'none',
            'risk_reported' => $riskAlert,
            'reportable_status' => $review->latestReportabilityAnalysis?->status,
            'bundle_connection_status' => $connection['connected'] ? 'connected' : 'not_connected',
            'bundle_mapping_status' => $mapping === null ? 'missing' : 'exact',
            'draft_text' => $draftText,
            'magic_link_allowed' => in_array((int) $review->rating, $magicLinkRatings, true) && ! $riskAlert && ! $reportable,
        ];
    }

    private function latestDraft(Review $review): ?ReviewReplyDraft
    {
        if ($review->relationLoaded('replyDrafts')) {
            return $review->replyDrafts->sortByDesc('id')->first();
        }

        return $review->replyDrafts()->latest('id')->first();
    }

    private function hasLocalOwnerReply(Review $review, ?ReviewReplyDraft $draft): bool
    {
        return $review->is_answered
            || $review->has_owner_answer
            || filled($review->owner_answer)
            || filled($review->owner_reply_text)
            || $draft?->publish_status === ReviewReplyPublishStatus::PUBLISHED;
    }

    private function hasOpenRiskAlert(Review $review): bool
    {
        return ReviewRiskAlert::query()
            ->where('review_id', $review->id)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->exists();
    }

    private function isReportable(Review $review): bool
    {
        return in_array($review->latestReportabilityAnalysis?->status, [
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
        ], true);
    }

    private function exactMapping(Review $review): ?ReviewProviderMapping
    {
        $query = ReviewProviderMapping::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('location_id', $review->location_id)
            ->where('provider', 'bundlesocial')
            ->where('status', 'eligible')
            ->whereNotNull('provider_review_id')
            ->where(function ($query) use ($review): void {
                $query
                    ->where('greplio_review_id', $review->id)
                    ->orWhere('external_review_id', $review->external_review_id);
            });

        if ($query->count() !== 1) {
            return null;
        }

        return $query->first();
    }

    private function draftIsSafe(?string $draftText): bool
    {
        if ($draftText === null) {
            return false;
        }

        $squished = Str::squish($draftText);

        if (Str::length($squished) < 20) {
            return false;
        }

        return preg_match('/https?:\/\/|www\./i', $squished) !== 1;
    }
}
