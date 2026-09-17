<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssueStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\Review;
use App\Models\ReviewRiskAlert;

/**
 * Step 26B — turns the canonical analysis store into the customer-facing
 * Customer Issues workflow rows.
 *
 * One row per review, always pointing at the newest valid analysis for the
 * current prompt version. Reviews whose analysis says NO_SPECIFIC_ISSUE stay in
 * Reviews and never become Customer Issues, so a positive or rating-only review
 * can never inflate the issue list.
 */
class CustomerIssueMaterializer
{
    /**
     * @return array{created: int, updated: int, skipped: int}
     */
    public function materializeTenant(int $tenantId, ?int $locationId = null): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        $query = CustomerIssueAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->where('contract_valid', true)
            ->where('primary_issue_code', '!=', CustomerIssueCode::NO_SPECIFIC_ISSUE)
            ->orderBy('id');

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }

        $seenReviews = [];

        foreach ($query->cursor() as $analysis) {
            if (isset($seenReviews[$analysis->review_id])) {
                continue;
            }

            $seenReviews[$analysis->review_id] = true;

            $review = Review::query()->find($analysis->review_id);

            if ($review === null || $review->source_removed_at !== null) {
                $skipped++;

                continue;
            }

            $existing = CustomerIssue::query()
                ->where('tenant_id', $tenantId)
                ->where('review_id', $review->id)
                ->first();

            $this->materialize($review, $analysis);

            $existing === null ? $created++ : $updated++;
        }

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }

    public function materialize(Review $review, ?CustomerIssueAnalysis $analysis = null): ?CustomerIssue
    {
        $analysis ??= $this->latestIssueAnalysis($review);

        if ($analysis === null) {
            return null;
        }

        $issue = CustomerIssue::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->first();

        if ($issue === null) {
            $legacy = $this->legacyStatus($review);

            return CustomerIssue::query()->create([
                'tenant_id' => $review->tenant_id,
                'location_id' => $review->location_id,
                'review_id' => $review->id,
                'analysis_id' => $analysis->id,
                'status' => $legacy['status'] ?? CustomerIssueStatus::defaultForPriority($analysis->priority),
                'resolved_at' => $legacy['resolved_at'] ?? null,
                'dismissed_at' => $legacy['dismissed_at'] ?? null,
            ]);
        }

        $issue->analysis_id = $analysis->id;
        $issue->location_id = $review->location_id;

        /*
         * A human decision (resolved / dismissed) is never overwritten by a
         * newer analysis. An open row keeps following the intelligence priority.
         */
        if ($issue->isOpen()) {
            $issue->status = CustomerIssueStatus::defaultForPriority($analysis->priority);
            $issue->resolved_at = null;
            $issue->dismissed_at = null;
        }

        $issue->save();

        return $issue;
    }

    public function latestIssueAnalysis(Review $review): ?CustomerIssueAnalysis
    {
        /*
         * Step 26B.2 — the newest valid analysis decides, whatever prompt
         * version produced it: a calibration that finds no real issue takes the
         * review out of Customer Issues instead of leaving the older row behind.
         */
        $analysis = CustomerIssueAnalysis::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->where('contract_valid', true)
            ->orderByDesc('analyzed_at')
            ->orderByDesc('id')
            ->first();

        if ($analysis === null || $analysis->primary_issue_code === CustomerIssueCode::NO_SPECIFIC_ISSUE) {
            return null;
        }

        return $analysis;
    }

    /**
     * Existing resolved/dismissed work is reused where it exists: a legacy Risk
     * Alert that a manager already closed is not silently reopened as a new
     * issue. Open legacy alerts carry no decision, so the intelligence priority
     * decides the default workflow status.
     *
     * @return array{status: string, resolved_at: mixed, dismissed_at: mixed}|null
     */
    private function legacyStatus(Review $review): ?array
    {
        $alert = ReviewRiskAlert::query()
            ->where('tenant_id', $review->tenant_id)
            ->where('review_id', $review->id)
            ->whereIn('status', [ReviewRiskAlertStatus::RESOLVED, ReviewRiskAlertStatus::DISMISSED])
            ->orderByDesc('resolved_at')
            ->orderByDesc('id')
            ->first();

        if ($alert === null) {
            return null;
        }

        if ($alert->status === ReviewRiskAlertStatus::RESOLVED) {
            return [
                'status' => CustomerIssueStatus::RESOLVED,
                'resolved_at' => $alert->resolved_at ?? $alert->updated_at,
                'dismissed_at' => null,
            ];
        }

        return [
            'status' => CustomerIssueStatus::DISMISSED,
            'resolved_at' => null,
            'dismissed_at' => $alert->resolved_at ?? $alert->updated_at,
        ];
    }
}
