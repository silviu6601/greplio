<?php

namespace App\Services\Greplio\Outcomes;

use App\Constants\GreplioOutcomeSignal;
use App\Models\BusinessIssue;
use App\Models\GreplioOutcomeSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationVisibilitySnapshot;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Step 17A — periodic append-only outcome snapshots (metrics only).
 *
 * Weekly/monthly canonical aggregates per (tenant, location, signal).
 * No raw review text, no PII, no per-render writes. Populated by the
 * portfolio cycle / scheduled refresh when due.
 */
class GreplioOutcomeSnapshotService
{
    public const PERIOD_WEEK = 'week';

    public const PERIOD_MONTH = 'month';

    public function weeklyPeriods(Carbon $now): array
    {
        $start = $now->copy()->subDays(7)->startOfDay();
        $end = $now->copy()->endOfDay();

        return ['start' => $start->toDateString(), 'end' => $end->toDateString()];
    }

    public function monthlyPeriods(Carbon $now): array
    {
        $start = $now->copy()->subDays(30)->startOfDay();
        $end = $now->copy()->endOfDay();

        return ['start' => $start->toDateString(), 'end' => $end->toDateString()];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function refreshIfDue(Tenant $tenant, array $locationIds, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $created = 0;
        foreach ([self::PERIOD_WEEK, self::PERIOD_MONTH] as $periodType) {
            $periods = $periodType === self::PERIOD_WEEK
                ? $this->weeklyPeriods($now)
                : $this->monthlyPeriods($now);
            if ($this->periodAlreadyObserved($tenant, $periodType, $periods['start'])) {
                continue;
            }
            foreach ($locationIds as $locationId) {
                foreach ($this->snapshotsForLocation($tenant, (int) $locationId, $periodType, $periods, $now) as $snapshot) {
                    GreplioOutcomeSnapshot::query()->updateOrCreate(
                        [
                            'tenant_id' => $tenant->id,
                            'location_id' => $locationId,
                            'signal_type' => $snapshot['signal_type'],
                            'signal_key' => $snapshot['signal_key'],
                            'period_type' => $periodType,
                            'period_start' => $periods['start'],
                        ],
                        [
                            'period_end' => $periods['end'],
                            'value' => $snapshot['value'],
                            'source_fingerprint' => $snapshot['source_fingerprint'],
                            'observed_at' => $now,
                        ],
                    );
                    $created++;
                }
            }
        }

        return ['created' => $created];
    }

    private function periodAlreadyObserved(Tenant $tenant, string $periodType, string $periodStart): bool
    {
        return GreplioOutcomeSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('period_type', $periodType)
            ->where('period_start', $periodStart)
            ->exists();
    }

    /**
     * @param  array<string, string>  $periods
     * @return array<int, array<string, mixed>>
     */
    private function snapshotsForLocation(Tenant $tenant, int $locationId, string $periodType, array $periods, Carbon $now): array
    {
        $from = Carbon::parse($periods['start']);
        $to = Carbon::parse($periods['end'])->endOfDay();
        $fingerprint = 'outcome:'.$periodType.':'.$periods['start'].':'.$now->toDateString();

        $reviews = Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('reviewed_at', '>=', $from)
            ->where('reviewed_at', '<', $to)
            ->selectRaw('count(*) as count, avg(rating) as avg_rating')
            ->first();

        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('last_observed_at', '>=', $from)
            ->where('last_observed_at', '<', $to)
            ->count();

        $tasksCompleted = ReputationTask::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('completed_at', '>=', $from)
            ->where('completed_at', '<', $to)
            ->count();

        $postsPublished = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('publish_status', 'published')
            ->where('published_at', '>=', $from)
            ->where('published_at', '<', $to)
            ->count();

        $snapshots = [
            [
                'signal_type' => GreplioOutcomeSignal::REVIEW_VELOCITY,
                'signal_key' => 'all',
                'value' => [
                    'review_count' => (int) ($reviews->count ?? 0),
                    'avg_rating' => $reviews->avg_rating !== null ? round((float) $reviews->avg_rating, 2) : null,
                ],
                'source_fingerprint' => $fingerprint,
            ],
            [
                'signal_type' => GreplioOutcomeSignal::NEGATIVE_THEME,
                'signal_key' => 'all',
                'value' => ['issue_evidence_count' => $issues],
                'source_fingerprint' => $fingerprint,
            ],
            [
                'signal_type' => GreplioOutcomeSignal::TASK_COMPLETION,
                'signal_key' => 'all',
                'value' => ['tasks_completed' => $tasksCompleted],
                'source_fingerprint' => $fingerprint,
            ],
            [
                'signal_type' => GreplioOutcomeSignal::POST_PUBLICATION,
                'signal_key' => 'all',
                'value' => ['posts_published' => $postsPublished],
                'source_fingerprint' => $fingerprint,
            ],
        ];

        // Visibility position snapshot per like-for-like term+origin.
        $visibilityRows = LocationVisibilitySnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $locationId)
            ->where('searched_at', '<', $to)
            ->get()
            ->groupBy(fn (LocationVisibilitySnapshot $row): string => ($row->tracked_term_id ?? 0).':'.($row->metadata['origin_role'] ?? 'legacy'));
        foreach ($visibilityRows as $key => $rows) {
            $latest = $rows->sortByDesc('searched_at')->first();
            $snapshots[] = [
                'signal_type' => GreplioOutcomeSignal::VISIBILITY_POSITION,
                'signal_key' => (string) $key,
                'value' => [
                    'target_found' => (bool) $latest->target_found,
                    'target_position' => $latest->target_position,
                    'searched_at' => $latest->searched_at?->toDateTimeString(),
                ],
                'source_fingerprint' => $fingerprint,
            ];
        }

        return $snapshots;
    }
}
