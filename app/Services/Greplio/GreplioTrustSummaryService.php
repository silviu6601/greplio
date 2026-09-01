<?php

namespace App\Services\Greplio;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Models\GreplioTrustRecord;
use App\Models\LocalVisibilityManagerAnalysis;
use App\Models\LocationSeoSuggestion;
use App\Models\ReviewReplyDraft;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;

/**
 * Step 5B — deterministic trust summary (read-only).
 *
 * Derives factual lifecycle counts from EXISTING persisted data only. No AI,
 * no provider calls, no writes. Prepared != approved != published; each
 * stage stays distinct. Edit detection is only reported when the system
 * genuinely persists an original snapshot (it does not today, so those
 * metrics are NOT_MEASURABLE). No "AI accuracy" or confidence scores.
 */
class GreplioTrustSummaryService
{
    /** Conservative minimum sample before any rate could be shown. */
    public const MIN_SAMPLE_FOR_RATE = 5;

    private const AI_REPLY_GENERATORS = ['openai', 'deepseek', 'greplio_ai'];

    /**
     * @return array<string, mixed>
     */
    public function summaryFor(Tenant $tenant): array
    {
        $content = $this->contentSummary($tenant);
        $reviews = $this->reviewSummary($tenant);
        $visibility = $this->visibilitySummary($tenant);
        $autonomy = $this->autonomySummary($tenant);

        return [
            'content' => $content,
            'reviews' => $reviews,
            'autonomy' => $autonomy,
            'profile' => [
                'measurable' => false,
                'note' => 'No canonical persisted per-issue fixed history yet.',
            ],
            'visibility' => $visibility,
            'customer_visible_signal' => $this->customerVisibleSignal($content, $reviews),
            'small_sample_policy' => 'Counts are shown as facts. No approval/acceptance rate is shown below a minimum sample of '.self::MIN_SAMPLE_FOR_RATE.', and no "AI accuracy" score is ever produced.',
            'no_accuracy_score' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentSummary(Tenant $tenant): array
    {
        $prepared = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('metadata->manager->prepared_by', GoogleContentManagerPreparationService::PREPARED_BY)
            ->count();

        $publishedVerified = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('publish_status', BundleGooglePostPublisher::STATUS_PUBLISHED)
            ->whereNotNull('provider_confirmed_at')
            ->count();

        $rejected = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_REJECTED,
                BundleGooglePostPublisher::STATUS_ARCHIVED,
            ])
            ->count();

        return [
            'prepared' => $prepared,
            'approved_unchanged' => null,
            'approved_edited' => null,
            'rejected' => $rejected,
            'published_verified' => $publishedVerified,
            'reliable_edit_detection' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewSummary(Tenant $tenant): array
    {
        $preparedAi = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('generator_slug', self::AI_REPLY_GENERATORS)
            ->count();

        $approved = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', ReviewReplyDraftStatus::APPROVED)
            ->count();

        $rejected = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', ReviewReplyDraftStatus::REJECTED)
            ->count();

        $published = ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('publish_status', ReviewReplyPublishStatus::PUBLISHED)
            ->count();

        return [
            'prepared_ai' => $preparedAi,
            'approved' => $approved,
            'approved_unchanged' => null,
            'approved_edited' => null,
            'rejected' => $rejected,
            'published' => $published,
            'reliable_edit_detection' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function visibilitySummary(Tenant $tenant): array
    {
        $prepared = LocalVisibilityManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->count();

        $accepted = LocalVisibilityManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', LocalVisibilityManagerAnalysis::STATUS_ACCEPTED)
            ->count();

        return [
            'analyses_prepared' => $prepared,
            'accepted' => $accepted,
            'note' => 'Analysis acceptance is Greplio internal validation, not customer approval.',
        ];
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $reviews
     */
    private function customerVisibleSignal(array $content, array $reviews): ?string
    {
        $parts = [];

        if ((int) $content['prepared'] > 0) {
            $parts[] = sprintf(
                'Greplio has prepared %d Google post%s for review; %d published and verified on Google.',
                (int) $content['prepared'],
                (int) $content['prepared'] === 1 ? '' : 's',
                (int) $content['published_verified'],
            );
        }

        if ((int) $reviews['prepared_ai'] > 0) {
            $parts[] = sprintf(
                'Greplio prepared %d reply draft%s; %d published.',
                (int) $reviews['prepared_ai'],
                (int) $reviews['prepared_ai'] === 1 ? '' : 's',
                (int) $reviews['published'],
            );
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * @return array<string, mixed>
     */
    private function autonomySummary(Tenant $tenant): array
    {
        $counts = app(GreplioTrustRecordService::class)->lifecycleCounts($tenant);

        return [
            'greplio_prepared' => $counts['prepared'],
            'human_approved' => $counts['human_approved'],
            'policy_authorized' => $counts['policy_authorized'],
            'auto_executed' => $counts['executed'],
            'manually_executed' => GreplioTrustRecord::query()
                ->where('tenant_id', $tenant->id)
                ->where('event_type', GreplioTrustEventType::EXECUTED)
                ->where('actor_type', GreplioTrustActorType::USER)
                ->count(),
            'verified' => $counts['verified'],
            'failed' => $counts['failed'],
            'rejected' => $counts['rejected_cancelled'],
            'outcomes_observed' => $counts['outcome_observed'],
            'no_accuracy_score' => true,
        ];
    }
}
