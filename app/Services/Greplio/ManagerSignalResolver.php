<?php

namespace App\Services\Greplio;

use App\Constants\ReviewReplyDraftStatus;
use App\Constants\ReviewReplyPublishStatus;
use App\Constants\ReviewReportabilityStatus;
use App\Constants\ReviewRiskAlertStatus;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Deterministic manager-signal semantics shared by the Dashboard Greplio
 * Manager and the Reviews-page Review Manager.
 *
 * The managers must surface HUMAN DECISIONS, not raw database backlog. This
 * resolver is the single definition of "needs human attention now" for the
 * manager layer. It is orchestration only: it reads existing tenant-scoped
 * records and never mutates domain truth.
 *
 * Key semantics:
 * - Alert-row counts are never called "reviews". Review-level counts are
 *   distinct reviews.
 * - One review can carry several open risk alerts (same underlying issue);
 *   managers deduplicate around the review.
 * - A review is a current human decision when at least one of these is true:
 *   1. it is unanswered AND has an open high/critical risk signal;
 *   2. its latest reportability analysis requires a human decision;
 *   3. it has an unanswered pending draft marked for human escalation;
 *   4. it has a draft blocked from publishing.
 * - Reviews that already have an owner response are handled work (visible in
 *   detailed pages), not a new manager decision, unless a separate policy or
 *   escalation decision still exists.
 * - Rating-only / monitor-only over-sensitive alerts are corrected using the
 *   stored triage severity (written by ReviewRiskTriageService) when present.
 */
class ManagerSignalResolver
{
    /**
     * @var array<string, int>
     */
    private const SEVERITY_ORDER = [
        'low' => 1,
        'medium' => 2,
        'high' => 3,
        'critical' => 4,
    ];

    /**
     * @var array<int, string>
     */
    private const HIGH_CRITICAL_SEVERITIES = ['high', 'critical'];

    /**
     * @var array<int, string>
     */
    private const REPORTABLE_STATUSES = [
        ReviewReportabilityStatus::LIKELY_REPORTABLE,
        ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
        ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
    ];

    /**
     * Open risk-alert rows for the tenant's accessible locations.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, array{id: int, review_id: int<0, max>, location_id: int<0, max>, severity: string}>
     */
    public function openRiskAlertRows(Tenant $tenant, array $locationIds): Collection
    {
        return ReviewRiskAlert::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('status', ReviewRiskAlertStatus::OPEN)
            ->get(['id', 'review_id', 'location_id', 'severity', 'metadata'])
            ->map(fn (ReviewRiskAlert $alert): array => [
                'id' => (int) $alert->id,
                'review_id' => (int) $alert->review_id,
                'location_id' => (int) $alert->location_id,
                'severity' => $this->effectiveSeverity($alert),
            ]);
    }

    /**
     * Effective severity for an alert: the triage-repaired severity written
     * by ReviewRiskTriageService when present, otherwise the stored severity.
     * This corrects rating-only / monitor-only rows that were historically
     * stored as high/critical.
     */
    public function effectiveSeverity(ReviewRiskAlert $alert): string
    {
        $triage = $alert->metadata['risk_alert_triage'] ?? null;
        $severity = is_array($triage) ? ($triage['severity'] ?? null) : null;

        if (is_string($severity) && $severity !== '') {
            return $severity;
        }

        return (string) $alert->severity;
    }

    /**
     * Highest effective severity per distinct review with an open alert.
     *
     * @param  Collection<int, array{id: int, review_id: int, location_id: int, severity: string}>  $rows
     * @return Collection<int, string> review_id => severity
     */
    public function effectiveSeverityByReview(Collection $rows): Collection
    {
        return $rows
            ->groupBy('review_id')
            ->map(function (Collection $group): string {
                $max = 'low';

                foreach ($group as $row) {
                    $severity = (string) $row['severity'];

                    if (($this::SEVERITY_ORDER[$severity] ?? 0) > ($this::SEVERITY_ORDER[$max] ?? 0)) {
                        $max = $severity;
                    }
                }

                return $max;
            });
    }

    /**
     * Reviews without any owner response in the tenant's accessible locations.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, int>
     */
    public function unansweredReviewIds(Tenant $tenant, array $locationIds): Collection
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('is_answered', false)
            ->where('has_owner_answer', false)
            ->whereNull('owner_answer')
            ->whereNull('owner_reply_text')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
    }

    /**
     * Distinct unanswered reviews with an open high/critical risk signal.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, int>
     */
    public function highCriticalUnansweredReviewIds(Tenant $tenant, array $locationIds): Collection
    {
        $unanswered = $this->unansweredReviewIds($tenant, $locationIds)
            ->flip();

        return $this->effectiveSeverityByReview($this->openRiskAlertRows($tenant, $locationIds))
            ->filter(fn (string $severity): bool => in_array($severity, self::HIGH_CRITICAL_SEVERITIES, true))
            ->keys()
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $unanswered->has($id))
            ->values();
    }

    /**
     * Distinct reviews whose latest reportability analysis needs a human
     * policy decision.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, int>
     */
    public function reportableReviewIds(Tenant $tenant, array $locationIds): Collection
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereHas('latestReportabilityAnalysis', fn (Builder $query): Builder => $query->whereIn('status', self::REPORTABLE_STATUSES))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values();
    }

    /**
     * Distinct unanswered reviews with a pending draft marked for human
     * escalation (Greplio cannot safely prepare a normal response).
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, int<1, max>>
     */
    public function escalatedDraftReviewIds(Tenant $tenant, array $locationIds): Collection
    {
        $unanswered = $this->unansweredReviewIds($tenant, $locationIds)
            ->flip();

        return ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('requires_human_escalation', true)
            ->whereIn('status', [ReviewReplyDraftStatus::PENDING_REVIEW, ReviewReplyDraftStatus::NEEDS_APPROVAL])
            ->pluck('review_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0 && $unanswered->has($id))
            ->unique()
            ->values();
    }

    /**
     * Distinct reviews with a draft blocked from publishing.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, int<1, max>>
     */
    public function blockedDraftReviewIds(Tenant $tenant, array $locationIds): Collection
    {
        return ReviewReplyDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('publish_status', ReviewReplyPublishStatus::PUBLISH_BLOCKED)
            ->pluck('review_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();
    }

    /**
     * Distinct reviews that genuinely need a human decision right now.
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, int>
     */
    public function needsHumanDecisionReviewIds(Tenant $tenant, array $locationIds): Collection
    {
        return $this->highCriticalUnansweredReviewIds($tenant, $locationIds)
            ->merge($this->reportableReviewIds($tenant, $locationIds))
            ->merge($this->escalatedDraftReviewIds($tenant, $locationIds))
            ->merge($this->blockedDraftReviewIds($tenant, $locationIds))
            ->unique()
            ->sort()
            ->values();
    }

    /**
     * Distinct review count per location for a set of review ids.
     *
     * @param  Collection<int, int>  $reviewIds
     * @param  array<int, int>  $locationIds
     * @return array<int, int> location_id => count
     */
    public function countByLocation(Collection $reviewIds, Tenant $tenant, array $locationIds): array
    {
        if ($reviewIds->isEmpty()) {
            return [];
        }

        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->whereIn('id', $reviewIds)
            ->selectRaw('location_id, count(*) as total')
            ->groupBy('location_id')
            ->pluck('total', 'location_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }
}
