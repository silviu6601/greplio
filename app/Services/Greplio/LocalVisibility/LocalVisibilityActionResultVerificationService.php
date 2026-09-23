<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GreplioLocalVisibilityLifecycle;
use App\Models\GoogleProfileHealthIssue;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;
use App\Models\LocationVisibilitySnapshot;
use App\Models\ReviewRequestCampaign;

/**
 * Step 31D — close the loop.
 *
 * When Greplio can deterministically prove the recommended target was actually
 * completed, it records the completion, keeps measuring with the same eligible
 * search contract, and after the planned number of weekly cycles reports one
 * deterministic outcome: IMPROVED / UNCHANGED / DECLINED / INSUFFICIENT_DATA.
 *
 * Never causation: "visibility improved after this action", not "this action
 * improved your ranking".
 */
class LocalVisibilityActionResultVerificationService
{
    public const RESULT_IMPROVED = 'IMPROVED';

    public const RESULT_UNCHANGED = 'UNCHANGED';

    public const RESULT_DECLINED = 'DECLINED';

    public const RESULT_INSUFFICIENT_DATA = 'INSUFFICIENT_DATA';

    /** A meaningful movement in observed position. */
    private const MEANINGFUL_POSITION_DELTA = 0.5;

    public function __construct(
        private readonly LocalVisibilityMetricsService $metrics,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function refresh(Location $location): array
    {
        $row = LocalVisibilityActionDecision::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();

        if ($row === null || blank($row->authorized_action_type)) {
            return ['status' => 'no_authorized_action'];
        }

        if ($row->action_completed_at === null) {
            $completion = $this->detectCompletion($location, $row);

            if ($completion === null) {
                return ['status' => 'awaiting_action_completion'];
            }

            $row->forceFill([
                'action_completed_at' => now(),
                'verification_started_at' => now(),
                'lifecycle_state' => GreplioLocalVisibilityLifecycle::CHECKING_RESULTS,
                'baseline_snapshot' => $row->baseline_snapshot ?: $this->baselineFor($location),
                'verification_result' => null,
                'verified_at' => null,
            ])->save();

            return ['status' => 'completion_recorded', 'evidence' => $completion];
        }

        $result = $this->compare($location, $row);

        if ($result !== null) {
            $row->forceFill([
                'verification_result' => $result,
                'verified_at' => now(),
            ])->save();
        }

        return [
            'status' => $result === null ? 'waiting_for_measurement_cycles' : 'verified',
            'result' => $result,
        ];
    }

    /**
     * Deterministic proof that the customer completed the recommended target.
     *
     * @return array<string, mixed>|null
     */
    private function detectCompletion(Location $location, LocalVisibilityActionDecision $row): ?array
    {
        return match ((string) $row->target_type) {
            LocalVisibilityActionRelevanceGate::TARGET_REVIEW_REQUEST_CAMPAIGN => $this->reviewCampaignCompletion($location, (int) $row->target_id),
            LocalVisibilityActionRelevanceGate::TARGET_PROFILE_HEALTH_ISSUE => $this->profileIssueCompletion($location, (int) $row->target_id),
            default => null,
        };
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reviewCampaignCompletion(Location $location, int $campaignId): ?array
    {
        $campaign = ReviewRequestCampaign::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereKey($campaignId)
            ->first();

        if ($campaign === null) {
            return null;
        }

        $sent = (int) $campaign->sent_count > 0 || in_array((string) $campaign->status, ['sent', 'sending', 'completed'], true);

        return $sent ? [
            'type' => 'review_request_campaign',
            'id' => (int) $campaign->id,
            'status' => (string) $campaign->status,
            'sent_count' => (int) $campaign->sent_count,
        ] : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function profileIssueCompletion(Location $location, int $issueId): ?array
    {
        $issue = GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereKey($issueId)
            ->first();

        if ($issue === null) {
            return null;
        }

        $verification = (array) $issue->verification;
        $verifiedFixed = ($verification['result'] ?? null) === 'verified_fixed'
            || ($verification['exists'] ?? null) === false;
        $resolved = (string) $issue->status === GoogleProfileHealthIssueStatus::RESOLVED
            && in_array((string) $issue->resolution_source, ['verified', 'user'], true);

        return ($verifiedFixed || $resolved) ? [
            'type' => 'profile_health_issue',
            'id' => (int) $issue->id,
            'status' => (string) $issue->status,
            'result' => (string) ($verification['result'] ?? ''),
        ] : null;
    }

    /**
     * Deterministic comparison over eligible measurements only.
     *
     * @return array<string, mixed>|null null while the planned cycles are still pending
     */
    private function compare(Location $location, LocalVisibilityActionDecision $row): ?array
    {
        $plan = (array) ($row->verification_plan ?? []);
        $cycles = max(1, (int) ($plan['recheck_after_cycles'] ?? 2));
        $startedAt = $row->verification_started_at ?? $row->action_completed_at;
        $baseline = (array) ($row->baseline_snapshot ?? []);

        if ($startedAt === null || $baseline === []) {
            return null;
        }

        $eligibleSnapshotIds = app(LocalVisibilitySearchQuality::class)->eligibleTermIds($location);

        $afterCount = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('tracked_term_id', $eligibleSnapshotIds)
            ->whereNull('invalidated_at')
            ->where('status', 'success')
            ->where('searched_at', '>=', $startedAt)
            ->count();

        /* One weekly cycle is ~2 observations (near + area) per eligible search. */
        $required = max(2, $cycles * 2);

        if ($afterCount < $required) {
            return null;
        }

        $current = $this->baselineFor($location);
        $baselinePosition = $this->comparablePosition($baseline);
        $currentPosition = $this->comparablePosition($current);

        if ($baselinePosition === null || $currentPosition === null) {
            return [
                'state' => self::RESULT_INSUFFICIENT_DATA,
                'message' => __('We do not have enough comparable measurements yet.'),
                'baseline' => $baseline,
                'current' => $current,
                'compared_at' => now()->toIso8601String(),
            ];
        }

        $delta = round($currentPosition - $baselinePosition, 2);
        $state = match (true) {
            $delta <= -self::MEANINGFUL_POSITION_DELTA => self::RESULT_IMPROVED,
            $delta >= self::MEANINGFUL_POSITION_DELTA => self::RESULT_DECLINED,
            default => self::RESULT_UNCHANGED,
        };

        $message = match ($state) {
            self::RESULT_IMPROVED => __('Visibility improved after this action across the next :cycles weekly measurements.', ['cycles' => $cycles]),
            self::RESULT_DECLINED => __('Visibility declined after this action across the next :cycles weekly measurements.', ['cycles' => $cycles]),
            default => __('Visibility was broadly unchanged across the next :cycles weekly measurements.', ['cycles' => $cycles]),
        };

        return [
            'state' => $state,
            'message' => $message,
            'baseline_position' => $baselinePosition,
            'current_position' => $currentPosition,
            'delta' => $delta,
            'cycles' => $cycles,
            'baseline' => $baseline,
            'current' => $current,
            'compared_at' => now()->toIso8601String(),
        ];
    }

    /**
     * The eligible measurement baseline used by the decision.
     *
     * @return array<string, mixed>
     */
    public function baselineFor(Location $location): array
    {
        $metrics = $this->metrics->forLocation($location);

        return [
            'captured_at' => now()->toIso8601String(),
            'observations' => (int) $metrics['observations_count'],
            'eligible_searches' => (int) $metrics['eligible_searches'],
            'near_found' => (int) ($metrics['near_business']['found'] ?? 0),
            'near_total' => (int) ($metrics['near_business']['total'] ?? 0),
            'near_average_position' => $metrics['near_business']['average_observed_position'] ?? null,
            'area_found' => (int) ($metrics['broader_area']['found'] ?? 0),
            'area_total' => (int) ($metrics['broader_area']['total'] ?? 0),
            'area_average_position' => $metrics['broader_area']['average_observed_position'] ?? null,
            'strongest_search' => $metrics['strongest_search']['term'] ?? null,
            'weakest_search' => $metrics['weakest_search']['term'] ?? null,
        ];
    }

    /**
     * A single comparable number: the average observed position across both
     * views, or null when the sample cannot support a comparison.
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function comparablePosition(array $snapshot): ?float
    {
        $positions = array_values(array_filter([
            $snapshot['near_average_position'] ?? null,
            $snapshot['area_average_position'] ?? null,
        ], fn (mixed $value): bool => $value !== null));

        if ($positions === []) {
            return null;
        }

        return round(array_sum($positions) / count($positions), 2);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resultFor(Location $location): ?array
    {
        $row = LocalVisibilityActionDecision::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();

        $result = $row?->verification_result;

        return is_array($result) && ($result['message'] ?? null) !== null ? $result : null;
    }
}
