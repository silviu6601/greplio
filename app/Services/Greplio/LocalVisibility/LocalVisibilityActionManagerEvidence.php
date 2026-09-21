<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GreplioLocalVisibilityActionKind;
use App\Constants\GreplioLocalVisibilityCapability;
use App\Constants\GreplioLocalVisibilityDecision;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRequestCampaign;
use Illuminate\Support\Carbon;

/**
 * Step 31C — the evidence packet the Local Visibility Action Manager reasons
 * over.
 *
 * Deterministic Greplio data only: measured visibility, verified profile
 * facts, reputation facts, existing content work and the current workflow
 * state. No raw provider payload, no secret, and nothing the customer cannot
 * be shown.
 */
class LocalVisibilityActionManagerEvidence
{
    private const REVIEW_MOMENTUM_DAYS = 30;

    private const CONTENT_RECENT_DAYS = 90;

    public function __construct(
        private readonly LocalVisibilityPortfolioService $portfolio,
        private readonly LocalVisibilitySearchQuality $searchQuality,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function packet(Location $location): array
    {
        /*
         * Step 31C.1 — the visibility slice comes from the SAME eligible
         * dataset the customer page uses (never from the portfolio row, which
         * would recurse and could accept ineligible searches).
         */
        $row = $this->portfolio->visibilityFor($location);
        $quality = $this->searchQuality->auditLocation($location);
        $profile = $this->profileEvidence($location);
        $reputation = $this->reputationEvidence($location, $row);
        $content = $this->contentEvidence($location);

        return [
            'location' => [
                'id' => (int) $location->id,
                'name' => (string) $location->name,
                'city' => (string) ($row['city'] ?? ''),
                'language' => (string) config('services.greplio.local_visibility.language_name', 'English'),
            ],
            'visibility' => [
                'near_state' => (string) $row['near_label'],
                'area_state' => (string) $row['area_label'],
                'trend' => (string) $row['trend_label'],
                'observations' => (int) $row['observations'],
                'enough_data' => (bool) $row['enough_data'],
                'data_state' => (string) $row['data_state'],
                'last_checked' => $row['last_checked'],
                'measurement_failures' => (int) $row['measurement_failures'],
                'intelligence_state' => (string) ($row['intelligence_state'] ?? ''),
                'location_truth_state' => (string) $row['location_truth_state'],
                'strongest_search' => $row['strongest_search'],
                'weakest_search' => $row['weakest_search'],
                /* Step 31C.1 — never compare a valid search to a retired one. */
                'comparison_available' => (bool) ($row['comparison_available'] ?? false),
                'eligible_searches' => (int) ($row['eligible_searches'] ?? 0),
                'single_valid_search_only' => (int) ($row['eligible_searches'] ?? 0) === 1,
                'searches' => array_map(fn (array $search): array => [
                    'term' => (string) $search['term'],
                    'observations' => (int) $search['observations'],
                    'near' => (string) $search['near']['label'],
                    'area' => (string) $search['area']['label'],
                    'trend' => (string) $search['trend'],
                ], (array) $row['searches']),
                'competitors' => array_map(fn (array $competitor): array => [
                    'name' => (string) $competitor['name'],
                    'appearances' => (int) $competitor['occurrences'],
                    'rating' => $competitor['rating'],
                    'review_count' => $competitor['review_count'],
                ], (array) $row['competitors']),
                'competitor_window_days' => (int) $row['competitor_window_days'],
            ],
            'search_quality' => [
                'tracked' => count($quality['valid']) + count($quality['rejected']),
                'limit' => $quality['limit'],
                'valid' => array_column($quality['valid'], 'term'),
                /*
                 * A retired phrase must never enter the AI context or the
                 * customer UI, so only its existence and reason are exposed.
                 */
                'rejected_count' => count($quality['rejected']),
                'rejected_reasons' => $this->rejectedReasonCounts($quality['rejected']),
                'replacement_pending' => $quality['rejected'] !== [],
                'proposed_replacements' => array_column($quality['proposed'], 'term'),
            ],
            'profile' => $profile,
            'reputation' => $reputation,
            'content' => $content,
            'workflow' => $this->workflowEvidence($location, $row, $profile, $reputation, $content),
            'system_work' => $this->systemWork($location),
            'allowed_decisions' => GreplioLocalVisibilityDecision::supported(),
            'allowed_capabilities' => GreplioLocalVisibilityCapability::supported(),
            'allowed_action_types' => LocalVisibilityActionManagerValidator::allowedActionTypes(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rejected
     * @return array<string, int>
     */
    private function rejectedReasonCounts(array $rejected): array
    {
        $counts = [];

        foreach ($rejected as $row) {
            foreach ((array) ($row['reasons'] ?? []) as $reason) {
                $counts[(string) $reason] = ($counts[(string) $reason] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>
     */
    private function profileEvidence(Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        $issues = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', GoogleProfileHealthIssueStatus::NEEDS_ACTION)
            ->orderBy('issue_role')
            ->orderBy('id')
            ->get(['id', 'issue_key', 'title', 'priority', 'action_type', 'why_it_matters']);

        return [
            'verified' => $snapshot !== null,
            'primary_category' => $snapshot?->primary_category,
            'additional_categories' => array_values((array) ($snapshot?->additional_categories ?? [])),
            'grounding_terms' => $this->searchQuality->groundingTokens($location),
            'description_present' => filled($snapshot?->description),
            'phone_present' => filled($snapshot?->phone),
            'website_present' => filled($snapshot?->website),
            'hours_present' => filled($snapshot?->work_hours),
            'photos' => (int) ($snapshot?->total_photos ?? 0),
            'is_claimed' => (bool) ($snapshot?->is_claimed ?? false),
            'open_issues' => $issues->map(fn (GoogleProfileHealthIssue $issue): array => [
                'id' => (int) $issue->id,
                'key' => (string) $issue->issue_key,
                'title' => (string) $issue->title,
                'priority' => (string) $issue->priority,
                'action_type' => (string) $issue->action_type,
                /* Whether Greplio can do it, or the owner must act in Google. */
                'action_capability' => (string) $issue->action_capability,
            ])->values()->all(),
            'open_issue_count' => $issues->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function reputationEvidence(Location $location, array $row): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        $recentReviews = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('reviewed_at', '>=', Carbon::now()->subDays(self::REVIEW_MOMENTUM_DAYS))
            ->count();

        $unanswered = Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('is_answered', false)
            ->count();

        $drafts = ReviewReplyDraft::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', ['pending_review', 'needs_approval'])
            ->count();

        $competitorReviews = collect((array) $row['competitors'])
            ->pluck('review_count')
            ->filter(fn (mixed $value): bool => $value !== null)
            ->map(fn (mixed $value): int => (int) $value);

        $competitorRatings = collect((array) $row['competitors'])
            ->pluck('rating')
            ->filter(fn (mixed $value): bool => $value !== null)
            ->map(fn (mixed $value): float => (float) $value);

        $ourReviewCount = $snapshot?->review_count !== null ? (int) $snapshot->review_count : null;
        $ourRating = $snapshot?->rating !== null ? (float) $snapshot->rating : null;

        /*
         * A "supported prominence gap" needs a real comparison with the
         * recurring competitors, not just a low number.
         */
        $supportedGap = $ourReviewCount !== null
            && $competitorReviews->isNotEmpty()
            && ($competitorReviews->median() >= max(1, $ourReviewCount) * 1.5
                || ($ourRating !== null && $competitorRatings->isNotEmpty() && $competitorRatings->max() >= $ourRating + 0.5));

        return [
            'rating' => $ourRating,
            'review_count' => $ourReviewCount,
            'reviews_last_'.$this->momentumKey() => $recentReviews,
            'unanswered_reviews' => $unanswered,
            'pending_reply_drafts' => $drafts,
            'competitor_review_median' => $competitorReviews->isNotEmpty() ? (int) $competitorReviews->median() : null,
            'competitor_rating_max' => $competitorRatings->isNotEmpty() ? round($competitorRatings->max(), 1) : null,
            'supported_prominence_gap' => $supportedGap,
            'review_requests' => $this->reviewRequestEvidence($location),
        ];
    }

    private function momentumKey(): string
    {
        return self::REVIEW_MOMENTUM_DAYS.'d';
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewRequestEvidence(Location $location): array
    {
        $campaigns = ReviewRequestCampaign::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByDesc('id')
            ->get(['id', 'status', 'sent_count', 'last_sent_at']);

        return [
            'campaigns' => $campaigns->count(),
            'draft_campaigns' => $campaigns->where('status', 'draft')->count(),
            'completed_campaigns' => $campaigns->where('status', 'completed')->count(),
            'last_sent_at' => $campaigns->max('last_sent_at'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentEvidence(Location $location): array
    {
        $since = Carbon::now()->subDays(self::CONTENT_RECENT_DAYS);

        $suggestions = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')
            ->get(['id', 'title', 'publish_status', 'published_at', 'status']);

        $prepared = $suggestions->whereIn('publish_status', ['draft', 'ready']);
        $published = $suggestions->where('publish_status', 'published');

        return [
            'recent_ideas' => $suggestions->take(5)->pluck('title')->filter()->values()->all(),
            'prepared_waiting' => $prepared->count(),
            'prepared_titles' => $prepared->pluck('title')->filter()->values()->take(5)->all(),
            'published_recent' => $published->count(),
            'last_published_at' => $published->max('published_at'),
            'similar_idea_already_prepared' => $prepared->isNotEmpty(),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $reputation
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function workflowEvidence(Location $location, array $row, array $profile, array $reputation, array $content): array
    {
        $underway = (int) $profile['open_issue_count'] > 0
            || (int) $content['prepared_waiting'] > 0
            || (int) $reputation['pending_reply_drafts'] > 0
            || (int) $reputation['review_requests']['draft_campaigns'] > 0;

        return [
            'action_already_prepared' => (int) $content['prepared_waiting'] > 0,
            'action_underway' => $underway,
            'customer_approval_required' => (int) $reputation['pending_reply_drafts'] > 0,
            'last_intervention_at' => collect([
                $content['last_published_at'],
                $reputation['review_requests']['last_sent_at'],
            ])->filter()->max(),
            'remeasurement_pending' => (string) ($row['next_step']['kind'] ?? '') === GreplioLocalVisibilityActionKind::SYSTEM_ACTION,
            'location_information_trusted' => (string) $row['location_truth_state'] === LocalVisibilityLocationTruthService::STATE_TRUSTED,
        ];
    }

    /**
     * The measurement maintenance Greplio performs itself, never the customer.
     *
     * @return array<int, array<string, mixed>>
     */
    private function systemWork(Location $location): array
    {
        /*
         * Step 31C.1 — one shared maintenance list, so the Action Manager and
         * the customer surface can never disagree about what Greplio is doing.
         */
        return $this->portfolio->maintenanceFor($location);
    }
}
