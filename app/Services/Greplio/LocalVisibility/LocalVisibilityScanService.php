<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Constants\LocationStatus;
use App\Dto\LocalVisibilityResultData;
use App\Dto\LocalVisibilitySearchData;
use App\Models\Location;
use App\Models\LocationVisibilityResult;
use App\Models\LocationVisibilitySnapshot;
use App\Models\LocationVisibilityTerm;
use App\Models\Tenant;
use App\Services\Greplio\LocalVisibility\Contracts\LocalVisibilityProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 4A — controlled local visibility scan for ONE tenant+location.
 *
 * Deterministic evidence only: resolve grounded tracked terms, call the
 * local visibility provider (read-only), match the user's own location,
 * persist an append-only snapshot with normalized results. Never writes to
 * Google/Bundle, never calls AI, never schedules recurring tracking.
 */
class LocalVisibilityScanService
{
    public function __construct(
        private readonly LocalVisibilityProvider $provider,
        private readonly LocationVisibilityTermService $termService,
        private readonly LocalVisibilityTargetMatcher $targetMatcher,
    ) {}

    /**
     * @param  array<int, string>  $termOverrides
     * @return array<string, mixed>
     */
    public function scan(Tenant $tenant, Location $location, array $termOverrides = [], int $limit = 3, bool $dryRun = false): array
    {
        $startedAt = microtime(true);

        if ((int) $location->tenant_id !== (int) $tenant->id) {
            return $this->outcome($startedAt, [
                'status' => 'blocked',
                'reason' => 'location_not_in_tenant',
                'terms_checked' => 0,
                'provider_requests' => 0,
                'target_found_count' => 0,
                'target_not_found_count' => 0,
                'results_stored' => 0,
                'failed' => 0,
                'skipped' => 1,
                'provider_cost_total' => 0.0,
            ]);
        }

        if ($location->status !== LocationStatus::ACTIVE) {
            return $this->outcome($startedAt, [
                'status' => 'blocked',
                'reason' => 'location_not_active',
                'terms_checked' => 0,
                'provider_requests' => 0,
                'target_found_count' => 0,
                'target_not_found_count' => 0,
                'results_stored' => 0,
                'failed' => 0,
                'skipped' => 1,
                'provider_cost_total' => 0.0,
            ]);
        }

        $terms = $this->termService->resolveTerms($location, $termOverrides, $limit);
        if ($terms->isEmpty()) {
            return $this->outcome($startedAt, [
                'status' => 'blocked',
                'reason' => 'no_tracked_terms',
                'terms_checked' => 0,
                'provider_requests' => 0,
                'target_found_count' => 0,
                'target_not_found_count' => 0,
                'results_stored' => 0,
                'failed' => 0,
                'skipped' => 1,
                'provider_cost_total' => 0.0,
            ]);
        }

        /** @var array<string, int|float> $counts */
        $counts = [
            'terms_checked' => 0,
            'provider_requests' => 0,
            'target_found_count' => 0,
            'target_not_found_count' => 0,
            'results_stored' => 0,
            'failed' => 0,
            'skipped' => 0,
            'provider_cost_total' => 0.0,
        ];
        $perTerm = [];

        foreach ($terms as $term) {
            $counts['terms_checked']++;

            if ($dryRun) {
                $perTerm[] = $this->preflightRow($term);
                $counts['skipped']++;

                continue;
            }

            $row = $this->scanTerm($location, $term, $counts);
            $perTerm[] = $row;
        }

        $status = $counts['failed'] > 0 && $counts['target_found_count'] === 0 ? 'partial_failure' : 'success';

        return $this->outcome($startedAt, $counts + [
            'status' => $status,
            'reason' => null,
            'location_id' => (int) $location->id,
            'location_name' => (string) $location->name,
            'terms' => $perTerm,
        ]);
    }

    /**
     * @param  array<string, int|float>  $counts
     * @return array<string, mixed>
     */
    private function scanTerm(Location $location, LocationVisibilityTerm $term, array &$counts): array
    {
        $latitude = (float) $location->latitude;
        $longitude = (float) $location->longitude;

        try {
            $search = $this->provider->search((string) $term->term, $latitude, $longitude);
            $counts['provider_requests']++;

            $match = $this->targetMatcher->match($location, $search);
            $results = $match['results'];
            $counts['results_stored'] += count($results);
            $counts['target_found_count'] += $match['target_found'] ? 1 : 0;
            $counts['target_not_found_count'] += $match['target_found'] ? 0 : 1;
            $counts['provider_cost_total'] = round($counts['provider_cost_total'] + (float) ($search->cost ?? 0.0), 6);

            $status = $results === [] ? LocationVisibilitySnapshot::STATUS_EMPTY : LocationVisibilitySnapshot::STATUS_SUCCESS;
            $snapshot = $this->persistSnapshot($location, $term, $search, $match, $status);
            $this->persistResults($snapshot, $results);

            return [
                'term' => (string) $term->term,
                'tracked_term_id' => (int) $term->id,
                'status' => $status,
                'target_found' => $match['target_found'],
                'target_position' => $match['target_position'],
                'match_method' => $match['match_method'],
                'result_count' => count($results),
                'provider_task_id' => $search->taskId,
                'provider_cost' => $search->cost,
                'snapshot_id' => (int) $snapshot->id,
            ];
        } catch (LocalVisibilityProviderException $exception) {
            $this->persistFailure($location, $term, $exception->errorClass, $exception->getMessage(), $latitude, $longitude);
            $counts['failed']++;
            $counts['target_not_found_count']++;

            return [
                'term' => (string) $term->term,
                'tracked_term_id' => (int) $term->id,
                'status' => $exception->errorClass,
                'error_class' => $exception->errorClass,
                'error_summary' => $this->safeSummary($exception->getMessage()),
                'target_found' => false,
                'target_position' => null,
                'result_count' => 0,
            ];
        } catch (ConnectionException $exception) {
            $this->persistFailure($location, $term, LocationVisibilitySnapshot::STATUS_TIMEOUT, 'The visibility provider did not respond in time.', $latitude, $longitude);
            $counts['failed']++;
            $counts['target_not_found_count']++;

            return [
                'term' => (string) $term->term,
                'tracked_term_id' => (int) $term->id,
                'status' => LocationVisibilitySnapshot::STATUS_TIMEOUT,
                'error_class' => LocationVisibilitySnapshot::STATUS_TIMEOUT,
                'error_summary' => 'The visibility provider did not respond in time.',
                'target_found' => false,
                'target_position' => null,
                'result_count' => 0,
            ];
        } catch (Throwable $exception) {
            $this->persistFailure($location, $term, LocationVisibilitySnapshot::STATUS_MALFORMED, $exception->getMessage(), $latitude, $longitude);
            $counts['failed']++;
            $counts['target_not_found_count']++;

            return [
                'term' => (string) $term->term,
                'tracked_term_id' => (int) $term->id,
                'status' => LocationVisibilitySnapshot::STATUS_MALFORMED,
                'error_class' => LocationVisibilitySnapshot::STATUS_MALFORMED,
                'error_summary' => 'The visibility provider returned an unreadable result.',
                'target_found' => false,
                'target_position' => null,
                'result_count' => 0,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $match
     */
    private function persistSnapshot(Location $location, LocationVisibilityTerm $term, LocalVisibilitySearchData $search, array $match, string $status): LocationVisibilitySnapshot
    {
        return LocationVisibilitySnapshot::create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'tracked_term_id' => $term->id,
            'searched_at' => $search->searchedAt !== null ? Carbon::parse($search->searchedAt) : now(),
            'search_origin_latitude' => $search->originLatitude,
            'search_origin_longitude' => $search->originLongitude,
            'search_origin_label' => 'location_coordinate',
            'provider' => $search->provider,
            'target_found' => $match['target_found'],
            'target_position' => $match['target_position'],
            'result_count' => count($match['results']),
            'provider_task_id' => $search->taskId,
            'check_url' => $search->checkUrl,
            'provider_cost' => $search->cost,
            'status' => $status,
            'error_class' => null,
            'error_summary' => null,
            'metadata' => [
                'term_provenance' => $term->metadata['provenance'] ?? null,
                'term_source_type' => $term->source_type,
                'term_source_id' => $term->source_id,
                'match_method' => $match['match_method'],
                'rank_semantics' => 'provider_result_position_in_selected_google_maps_result_set',
                'not_found_semantics' => 'target_absent_from_measured_result_window',
            ],
        ]);
    }

    /**
     * @param  array<int, LocalVisibilityResultData>  $results
     */
    private function persistResults(LocationVisibilitySnapshot $snapshot, array $results): void
    {
        foreach ($results as $result) {
            LocationVisibilityResult::create([
                'snapshot_id' => $snapshot->id,
                'position' => $result->position,
                'business_name' => $result->businessName,
                'place_id' => $result->placeId,
                'feature_id' => $result->featureId,
                'address' => $result->address,
                'latitude' => $result->latitude,
                'longitude' => $result->longitude,
                'rating_value' => $result->ratingValue,
                'rating_max' => $result->ratingMax,
                'votes_count' => $result->votesCount,
                'is_target' => $result->isTarget,
                'result_type' => $result->resultType,
                'metadata' => [
                    'metric_source' => 'provider_reported_google_maps_result',
                ],
            ]);
        }
    }

    private function persistFailure(Location $location, LocationVisibilityTerm $term, string $errorClass, string $message, float $latitude, float $longitude): void
    {
        try {
            LocationVisibilitySnapshot::create([
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'tracked_term_id' => $term->id,
                'searched_at' => now(),
                'search_origin_latitude' => $latitude,
                'search_origin_longitude' => $longitude,
                'search_origin_label' => 'location_coordinate',
                'provider' => $this->provider->providerSlug(),
                'target_found' => false,
                'target_position' => null,
                'result_count' => 0,
                'status' => $errorClass,
                'error_class' => $errorClass,
                'error_summary' => $this->safeSummary($message),
                'metadata' => [
                    'rank_semantics' => 'provider_result_position_in_selected_google_maps_result_set',
                ],
            ]);
        } catch (Throwable $persistException) {
            Log::warning('greplio.local_visibility.failure_persist_failed', [
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->id,
                'error_class' => $errorClass,
            ]);
        }
    }

    private function safeSummary(string $message): string
    {
        $login = (string) config('services.dataforseo.login');
        $password = (string) config('services.dataforseo.password');

        return Str::of($message)
            ->replace($login, '[redacted]')
            ->replace($password, '[redacted]')
            ->limit(300)
            ->toString();
    }

    /**
     * @return array<string, mixed>
     */
    private function preflightRow(LocationVisibilityTerm $term): array
    {
        return [
            'term' => (string) $term->term,
            'tracked_term_id' => (int) $term->id,
            'status' => 'preflight',
            'target_found' => null,
            'target_position' => null,
            'match_method' => null,
            'result_count' => 0,
            'provider_requests_expected' => 1,
        ];
    }

    /**
     * @param  array<string, mixed>  $counts
     * @return array<string, mixed>
     */
    private function outcome(float $startedAt, array $counts): array
    {
        return $counts + [
            'text_ai_calls' => 0,
            'image_ai_calls' => 0,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ];
    }
}
