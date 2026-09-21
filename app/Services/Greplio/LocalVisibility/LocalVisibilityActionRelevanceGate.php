<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GreplioLocalVisibilityActionRelevance;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;

/**
 * Step 31C.2 — the deterministic Action Relevance Gate.
 *
 * The Action Manager may propose an action. Before the customer sees it, this
 * gate must be able to explain the whole chain:
 *
 *   what was measured -> which supported business weakness exists -> why this
 *   specific action addresses it -> what Greplio already prepared -> what
 *   Greplio will measure afterwards.
 *
 * Prepared work existing elsewhere is never enough, and the gate never claims
 * that an action improves rankings.
 */
class LocalVisibilityActionRelevanceGate
{
    public const FAMILY_PROFILE = 'FIX_PROFILE';

    public const FAMILY_REVIEW_GROWTH = 'START_REVIEW_GROWTH';

    public const FAMILY_CONTENT = 'PREPARE_CONTENT';

    public const TARGET_PROFILE_HEALTH_ISSUE = 'profile_health_issue';

    public const TARGET_REVIEW_REQUEST_CAMPAIGN = 'review_request_campaign';

    public const TARGET_LOCATION_SETTINGS = 'location_settings';

    public const TARGET_NONE = 'none';

    public function __construct(
        private readonly LocalVisibilityGrowthPlaybook $playbook,
    ) {}

    /**
     * @param  array<string, mixed>  $action  candidate business action (decision, action_type, existing_workflow_id)
     * @param  array<string, mixed>  $packet  Action Manager evidence packet (deterministic facts)
     * @return array<string, mixed>
     */
    public function evaluate(Location $location, array $action, array $packet): array
    {
        /* A measurement prerequisite is not a growth action: it stays visible. */
        if ((string) ($action['action_type'] ?? '') === 'LOCATION_REVIEW') {
            return $this->result(
                GreplioLocalVisibilityActionRelevance::SUPPORTED,
                (string) ($action['why'] ?? ''),
                ['location_truth_state:'.(string) ($packet['visibility']['location_truth_state'] ?? '')],
                'Measurement prerequisite: Greplio cannot measure a market the verified profile does not support.',
                self::TARGET_LOCATION_SETTINGS,
                (int) $location->id,
                $action,
            );
        }

        $decision = (string) ($action['decision'] ?? $action['action_type'] ?? '');

        return match ($decision) {
            self::FAMILY_PROFILE => $this->profileDecision($location, $action, $packet),
            self::FAMILY_REVIEW_GROWTH => $this->reviewGrowthDecision($location, $action, $packet),
            self::FAMILY_CONTENT => $this->contentDecision($action, $packet),
            default => $this->unsupported($action, 'unknown_action_family', self::TARGET_NONE, null),
        };
    }

    /**
     * FIX_PROFILE: a verified, still-present Profile Health issue whose subject
     * affects how customers find or understand the business.
     *
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function profileDecision(Location $location, array $action, array $packet): array
    {
        $issueId = (int) ($action['existing_workflow_id'] ?? 0);

        if ($issueId <= 0) {
            return $this->unsupported($action, 'profile_action_without_target_issue', self::TARGET_PROFILE_HEALTH_ISSUE, null);
        }

        $issue = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereKey($issueId)
            ->first();

        if ($issue === null) {
            return $this->unsupported($action, 'profile_issue_not_found', self::TARGET_PROFILE_HEALTH_ISSUE, $issueId);
        }

        if ((string) $issue->status !== GoogleProfileHealthIssueStatus::NEEDS_ACTION) {
            return $this->unsupported($action, 'profile_issue_no_longer_open', self::TARGET_PROFILE_HEALTH_ISSUE, $issueId);
        }

        $verification = (array) $issue->verification;

        if (($verification['result'] ?? null) === 'verified_fixed' || ($verification['exists'] ?? null) === false) {
            return $this->unsupported($action, 'profile_issue_predicate_not_present', self::TARGET_PROFILE_HEALTH_ISSUE, $issueId);
        }

        if (! $this->hasMeasuredProblem($packet)) {
            return $this->unsupported($action, 'no_measured_visibility_problem', self::TARGET_PROFILE_HEALTH_ISSUE, $issueId);
        }

        $gate = (array) ($this->playbook->guidance()['relevance_gate'] ?? []);

        if (in_array((string) $issue->issue_key, (array) ($gate['non_visibility_remedy_issue_keys'] ?? []), true)) {
            /*
             * A Google Post issue is content work: it is not a defended remedy
             * for a measured search weakness.
             */
            return $this->unsupported($action, 'issue_is_not_a_visibility_remedy', self::TARGET_PROFILE_HEALTH_ISSUE, $issueId);
        }

        if (! in_array((string) $issue->issue_key, (array) ($gate['discoverability_issue_keys'] ?? []), true)) {
            return $this->unsupported($action, 'issue_not_discoverability_relevant', self::TARGET_PROFILE_HEALTH_ISSUE, $issueId);
        }

        return $this->result(
            GreplioLocalVisibilityActionRelevance::SUPPORTED,
            (string) $issue->why_it_matters,
            [
                'measured_problem:'.$this->measuredProblemReference($packet),
                'profile_health_issue:'.$issueId.':'.$issue->issue_key,
                'verification:'.(string) ($verification['source'] ?? '').'='.(string) ($verification['result'] ?? ''),
            ],
            (string) ($gate['profile_basis'] ?? ''),
            self::TARGET_PROFILE_HEALTH_ISSUE,
            $issueId,
            /*
             * The customer reads the verified object's own concept, not the
             * model's paraphrase (array_merge, so the model cannot keep its
             * wording).
             */
            array_merge($action, [
                'title' => $this->profileTitle($issue),
                'why' => (string) $issue->why_it_matters,
            ]),
        );
    }

    /**
     * START_REVIEW_GROWTH: a measured prominence gap against recurring
     * competitors plus a prepared review-request workflow to approve.
     *
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function reviewGrowthDecision(Location $location, array $action, array $packet): array
    {
        $gate = (array) ($this->playbook->guidance()['relevance_gate']['review_growth'] ?? []);
        $reputation = (array) ($packet['reputation'] ?? []);
        $competitors = (array) ($packet['visibility']['competitors'] ?? []);

        $recurring = array_values(array_filter(
            $competitors,
            fn (array $competitor): bool => (int) ($competitor['appearances'] ?? 0) >= (int) ($gate['min_competitor_occurrences'] ?? 4),
        ));

        if ($recurring === []) {
            return $this->unsupported($action, 'no_recurring_competitor_evidence', self::TARGET_REVIEW_REQUEST_CAMPAIGN, null);
        }

        $ourRating = $reputation['rating'] !== null ? (float) $reputation['rating'] : null;
        $ourReviews = $reputation['review_count'] !== null ? (int) $reputation['review_count'] : null;
        $bestRating = $reputation['competitor_rating_max'] !== null ? (float) $reputation['competitor_rating_max'] : null;
        $medianReviews = $reputation['competitor_review_median'] !== null ? (int) $reputation['competitor_review_median'] : null;

        $ratingGap = $ourRating !== null && $bestRating !== null ? round($bestRating - $ourRating, 1) : null;
        $reviewRatio = $ourReviews !== null && $medianReviews !== null && $medianReviews > 0
            ? round($ourReviews / $medianReviews, 2)
            : null;

        $ratingGapSupported = $ratingGap !== null && $ratingGap >= (float) ($gate['min_rating_gap'] ?? 0.3);
        $reviewGapSupported = $reviewRatio !== null && $reviewRatio <= (float) ($gate['max_review_ratio_vs_competitor_median'] ?? 0.75);

        if (! $ratingGapSupported && ! $reviewGapSupported) {
            return $this->unsupported($action, 'no_supported_reputation_gap', self::TARGET_REVIEW_REQUEST_CAMPAIGN, null);
        }

        if (! $this->hasMeasuredProblemForProminence($packet)) {
            return $this->unsupported($action, 'no_measured_prominence_problem', self::TARGET_REVIEW_REQUEST_CAMPAIGN, null);
        }

        /* The workflow the customer would approve must actually exist. */
        $campaign = ReviewRequestCampaign::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', 'draft')
            ->orderByDesc('id')
            ->first();

        if ($campaign === null) {
            return $this->unsupported($action, 'no_prepared_review_request_workflow', self::TARGET_REVIEW_REQUEST_CAMPAIGN, null);
        }

        return $this->result(
            GreplioLocalVisibilityActionRelevance::SUPPORTED,
            __('Recurring competitors in the same sampled searches show a stronger rating or review base than the verified profile.'),
            [
                'reputation:rating_gap='.($ratingGap ?? 'n/a'),
                'reputation:review_ratio='.($reviewRatio ?? 'n/a'),
                'recurring_competitors='.count($recurring),
                'review_request_campaign:'.$campaign->id.':'.$campaign->status,
            ],
            (string) ($gate['basis'] ?? ''),
            self::TARGET_REVIEW_REQUEST_CAMPAIGN,
            (int) $campaign->id,
            array_merge($action, [
                'title' => __('Approve and send the prepared review request campaign'),
                'why' => __('Recurring competitors in the same sampled searches show a stronger rating or review base than the verified profile.'),
            ]),
        );
    }

    /**
     * Content / Google Post work needs a playbook-defensible connection to the
     * measured weakness. Version 1 of the growth playbook has none, so a weak
     * search phrase alone never surfaces a post as the Local Visibility action.
     *
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $packet
     * @return array<string, mixed>
     */
    private function contentDecision(array $action, array $packet): array
    {
        $gate = (array) ($this->playbook->guidance()['relevance_gate'] ?? []);

        return $this->unsupported(
            $action,
            (bool) ($gate['content_family_requires_supported_reason'] ?? true)
                ? 'no_playbook_basis_for_content_as_visibility_remedy'
                : 'content_family_not_supported',
            self::TARGET_NONE,
            null,
        );
    }

    /**
     * A real measured visibility problem: a supported weak/strong comparison or
     * a declining trend on an eligible search.
     *
     * @param  array<string, mixed>  $packet
     */
    private function hasMeasuredProblem(array $packet): bool
    {
        $visibility = (array) ($packet['visibility'] ?? []);

        if (! (bool) ($visibility['enough_data'] ?? false)) {
            return false;
        }

        return (bool) ($visibility['comparison_available'] ?? false)
            || (string) ($visibility['trend'] ?? '') === 'Declining'
            || (string) ($visibility['area_state'] ?? '') === 'Needs attention';
    }

    /**
     * Prominence problems are reputation-shaped: a measured gap against
     * recurring competitors is enough, even when near-premises visibility is
     * already strong.
     *
     * @param  array<string, mixed>  $packet
     */
    private function hasMeasuredProblemForProminence(array $packet): bool
    {
        $visibility = (array) ($packet['visibility'] ?? []);

        if ((int) ($visibility['observations'] ?? 0) === 0) {
            return false;
        }

        return $this->hasMeasuredProblem($packet)
            || (array) ($packet['visibility']['competitors'] ?? []) !== [];
    }

    /**
     * @param  array<string, mixed>  $packet
     */
    private function measuredProblemReference(array $packet): string
    {
        $visibility = (array) ($packet['visibility'] ?? []);
        $weakest = $visibility['weakest_search'] ?? null;
        $strongest = $visibility['strongest_search'] ?? null;

        return implode('|', array_filter([
            'weakest='.($weakest ?? 'n/a'),
            'strongest='.($strongest ?? 'n/a'),
            'trend='.(string) ($visibility['trend'] ?? ''),
            'area='.(string) ($visibility['area_state'] ?? ''),
        ]));
    }

    private function profileTitle(GoogleProfileHealthIssue $issue): string
    {
        return (string) $issue->title;
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function unsupported(array $action, string $reason, string $targetType, int|string|null $targetId): array
    {
        return $this->result(
            GreplioLocalVisibilityActionRelevance::UNSUPPORTED,
            $reason,
            [],
            '',
            $targetType,
            $targetId,
            null,
        );
    }

    /**
     * @param  array<int, string>  $evidenceRefs
     * @param  array<string, mixed>|null  $action
     * @return array<string, mixed>
     */
    private function result(
        string $status,
        string $reason,
        array $evidenceRefs,
        string $playbookBasis,
        string $targetType,
        int|string|null $targetId,
        ?array $action,
    ): array {
        return [
            'action_relevance_status' => $status,
            'action_relevance_reason' => $reason,
            'action_evidence_refs' => $evidenceRefs,
            'playbook_basis' => $playbookBasis,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'action' => $status === GreplioLocalVisibilityActionRelevance::SUPPORTED ? $action : null,
        ];
    }
}
