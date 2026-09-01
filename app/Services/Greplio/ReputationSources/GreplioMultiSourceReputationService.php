<?php

namespace App\Services\Greplio\ReputationSources;

use App\Models\BusinessIssue;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\ReputationSourceLocation;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\ReviewProviders\ReviewSourceRegistry;
use Illuminate\Support\Carbon;

/**
 * Step 14A — deterministic multi-source reputation intelligence.
 *
 * Factual source metrics, freshness, source divergence, and cross-source
 * issue evidence. NEVER a blended overall rating; missing metrics are
 * NOT_AVAILABLE, never forced to zero. Google owner metrics remain from the
 * canonical Google profile snapshot.
 */
class GreplioMultiSourceReputationService
{
    public function __construct(
        private readonly ReviewSourceRegistry $registry,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function locationReputation(Tenant $tenant, Location $location, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $mappings = ReputationSourceLocation::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->get();

        // Google is always the primary baseline source — present even without
        // an explicit source-location row.
        $sources = collect([$this->googleBaselineSource($tenant, $location, $now)]);
        $configured = $mappings
            ->reject(fn (ReputationSourceLocation $mapping): bool => $mapping->source === 'google')
            ->map(function (ReputationSourceLocation $mapping) use ($tenant, $location, $now): array {
                $metrics = $this->sourceMetrics($tenant, $location, $mapping->source, $mapping->external_location_id, $now);

                return [
                    'source' => $mapping->source,
                    'state' => $this->sourceState($mapping, $now),
                    'external_location_id' => $mapping->external_location_id,
                    'external_url' => $mapping->external_url,
                    'last_success_at' => $mapping->last_success_at?->toDateTimeString(),
                    ...$metrics,
                ];
            })
            ->values();
        $sources = $sources->merge($configured)->values();

        $google = $sources->firstWhere('source', 'google');
        $divergence = [];
        if ($google !== null && is_numeric($google['rating'])) {
            $threshold = (float) config('services.greplio.reputation_sources.divergence_threshold', 1.0);
            foreach ($sources as $row) {
                if ($row['source'] === 'google' || ! is_numeric($row['rating'])) {
                    continue;
                }
                if (abs((float) $google['rating'] - (float) $row['rating']) >= $threshold) {
                    $divergence[] = [
                        'source' => $row['source'],
                        'google_rating' => (float) $google['rating'],
                        'source_rating' => (float) $row['rating'],
                        'wording' => 'Reputation differs materially across sources.',
                    ];
                }
            }
        }

        $issues = BusinessIssue::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->whereNotNull('evidence_sources')
            ->get();
        $crossSourceIssues = $issues->filter(fn (BusinessIssue $issue): bool => count($issue->evidence_sources ?? []) >= 2)
            ->map(fn (BusinessIssue $issue): array => [
                'issue_type' => (string) $issue->issue_type,
                'sources' => array_keys($issue->evidence_sources ?? []),
                'evidence_total' => (int) array_sum($issue->evidence_sources ?? []),
                'cross_source_status' => $issue->metadata['cross_source_status'] ?? 'single_source',
            ])
            ->values();

        return [
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'sources_configured' => $configured->count(),
            'sources' => $sources->all(),
            'source_divergence' => $divergence,
            'cross_source_issues' => $crossSourceIssues->all(),
            'no_blended_rating' => true,
        ];
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, mixed>
     */
    public function portfolioReputation(Tenant $tenant, array $locationIds): array
    {
        $rows = Location::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $locationIds)
            ->where('status', 'active')
            ->orderBy('name')
            ->get()
            ->map(fn (Location $location): array => $this->locationReputation($tenant, $location))
            ->values();

        return [
            'sources_connected' => ReputationSourceLocation::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', ['matched', 'active'])
                ->count(),
            'locations_with_source_gaps' => $rows->filter(fn (array $row): bool => $row['sources_configured'] < 2)->pluck('location_name')->values()->all(),
            'locations_with_reputation_risk' => BusinessIssue::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('location_id', $locationIds)
                ->whereIn('status', ['open', 'action_prepared', 'action_in_progress', 'monitoring', 'improving'])
                ->distinct('location_id')
                ->count('location_id'),
            'multi_source_issues' => $rows->flatMap(fn (array $row): array => $row['cross_source_issues'])->values(),
            'source_divergence' => $rows->flatMap(fn (array $row): array => $row['source_divergence'])->values(),
            'new_reviews_by_source' => $this->newReviewsBySource($tenant, $locationIds),
            'no_blended_rating' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sourceMetrics(Tenant $tenant, Location $location, string $source, string $externalLocationId, Carbon $now): array
    {
        if ($source === 'google') {
            $snapshot = BusinessProfileSnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first();

            return [
                'rating' => $snapshot?->rating,
                'total_reviews' => $snapshot?->review_count,
                'reviews_7d' => $this->countSince($tenant, $location, 'google', $now->copy()->subDays(7)),
                'reviews_30d' => $this->countSince($tenant, $location, 'google', $now->copy()->subDays(30)),
                'reviews_previous_30d' => $this->countRange($tenant, $location, 'google', $now->copy()->subDays(60), $now->copy()->subDays(30)),
            ];
        }

        $rating = Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('source', $source)
            ->whereNull('source_removed_at')
            ->whereNotNull('rating')
            ->avg('rating');

        return [
            'rating' => $rating !== null ? round((float) $rating, 2) : null,
            'total_reviews' => Review::query()->where('tenant_id', $tenant->id)->where('location_id', $location->id)->where('source', $source)->whereNull('source_removed_at')->count(),
            'reviews_7d' => $this->countSince($tenant, $location, $source, $now->copy()->subDays(7)),
            'reviews_30d' => $this->countSince($tenant, $location, $source, $now->copy()->subDays(30)),
            'reviews_previous_30d' => $this->countRange($tenant, $location, $source, $now->copy()->subDays(60), $now->copy()->subDays(30)),
            'provider_rating' => null,
            'provider_review_count' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function googleBaselineSource(Tenant $tenant, Location $location, Carbon $now): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        return [
            'source' => 'google',
            'state' => $snapshot !== null ? 'active' : 'not_configured',
            'external_location_id' => 'google',
            'external_url' => null,
            'last_success_at' => $snapshot?->synced_at?->toDateTimeString(),
            'rating' => $snapshot?->rating,
            'total_reviews' => $snapshot?->review_count,
            'reviews_7d' => $this->countSince($tenant, $location, 'google', $now->copy()->subDays(7)),
            'reviews_30d' => $this->countSince($tenant, $location, 'google', $now->copy()->subDays(30)),
            'reviews_previous_30d' => $this->countRange($tenant, $location, 'google', $now->copy()->subDays(60), $now->copy()->subDays(30)),
        ];
    }

    private function sourceState(ReputationSourceLocation $mapping, Carbon $now): string
    {
        if ($mapping->status === 'error') {
            return 'error';
        }
        if ($mapping->status === 'needs_confirmation') {
            return 'needs_confirmation';
        }
        if ($mapping->status === 'not_configured') {
            return 'not_configured';
        }
        if ($mapping->last_success_at === null) {
            return 'active';
        }
        $cadenceMinutes = (int) config('services.greplio.reputation_sources.'.$mapping->source.'.sync_cadence_minutes', 1440);

        return $mapping->last_success_at->gte($now->copy()->subMinutes($cadenceMinutes * 2)) ? 'active' : 'stale';
    }

    private function countSince(Tenant $tenant, Location $location, string $source, Carbon $since): int
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('source', $source)
            ->whereNull('source_removed_at')
            ->where('reviewed_at', '>=', $since)
            ->count();
    }

    private function countRange(Tenant $tenant, Location $location, string $source, Carbon $from, Carbon $to): int
    {
        return Review::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('source', $source)
            ->whereNull('source_removed_at')
            ->where('reviewed_at', '>=', $from)
            ->where('reviewed_at', '<', $to)
            ->count();
    }

    /**
     * @param  array<int, int>  $locationIds
     * @return array<string, int>
     */
    private function newReviewsBySource(Tenant $tenant, array $locationIds): array
    {
        $counts = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds)
            ->where('reviewed_at', '>=', now()->subDays(7))
            ->whereNull('source_removed_at')
            ->selectRaw('source, count(*) as aggregate')
            ->groupBy('source')
            ->pluck('aggregate', 'source');

        return $counts->map(fn (mixed $count): int => (int) $count)->all();
    }
}
