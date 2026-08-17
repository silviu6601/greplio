<?php

namespace App\Services\Greplio\BundleSocial;

use App\Constants\BundleReviewImportStatus;
use App\Constants\ReviewProviderMappingStatus;
use App\Models\BundleReviewImportRun;
use App\Models\Location;
use App\Models\ReviewProviderMapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

class BundleGoogleReviewImportService
{
    public function __construct(
        private readonly BundleGoogleReviewClient $reviewClient,
        private readonly LocationSocialDestinationResolver $destinationResolver,
        private readonly SocialConnectionService $connectionService,
        private readonly SocialAuditLogger $auditLogger,
    ) {}

    public function start(Location $location, int $count = 100): BundleReviewImportRun
    {
        $route = $this->destinationResolver->resolvePrimaryDestination($location, 'GOOGLE_BUSINESS');
        $workspace = $route->workspace;
        $connection = $route->connection;
        $binding = $route->binding;
        $destination = $route->destination;

        return $this->withWorkspaceLock($workspace, function () use ($location, $workspace, $connection, $binding, $destination, $count): BundleReviewImportRun {
            if ($connection->selected_channel_id !== $binding->provider_channel_id) {
                if (filled($connection->selected_channel_id)) {
                    $this->connectionService->unsetChannel($connection);
                }

                $this->connectionService->setChannel($connection, $binding->provider_channel_id);
                $connection = $connection->refresh();
            }

            $provider = $this->reviewClient->startImport([
                'teamId' => $workspace->external_team_id,
                'count' => max(1, min(250, $count)),
            ]);

            $run = BundleReviewImportRun::query()->updateOrCreate(
                [
                    'provider_import_id' => (string) ($provider['id'] ?? ''),
                ],
                [
                    'tenant_id' => $location->tenant_id,
                    'location_id' => $location->id,
                    'social_workspace_id' => $workspace->id,
                    'social_connection_id' => $connection->id,
                    'social_destination_id' => $destination->id,
                    'provider' => 'bundlesocial',
                    'external_team_id' => $workspace->external_team_id,
                    'provider_social_account_id' => $provider['socialAccountId'] ?? $connection->external_social_account_id,
                    'external_destination_id' => $binding->provider_channel_id,
                    'requested_count' => (int) ($provider['requestedCount'] ?? $count),
                    'reviews_imported' => (int) ($provider['reviewsImported'] ?? 0),
                    'status' => $this->normalizeStatus($provider['status'] ?? null),
                    'error' => $provider['error'] ?? null,
                    'rate_limit_reset_at' => $this->dateOrNull($provider['rateLimitResetAt'] ?? null),
                    'started_at' => $this->dateOrNull($provider['startedAt'] ?? null),
                    'completed_at' => $this->dateOrNull($provider['completedAt'] ?? null),
                    'metadata' => [
                        'provider_start_response' => $provider,
                        'source' => 'bundle_review_import_service',
                    ],
                ],
            );

            $this->auditLogger->record(
                $location->tenant,
                'social.review_import.started',
                auth()->user(),
                $run,
                [
                    'location_id' => $location->id,
                    'provider_import_id' => $run->provider_import_id,
                    'external_destination_id' => $binding->provider_channel_id,
                ],
            );

            return $run;
        });
    }

    public function reconcile(BundleReviewImportRun $run): BundleReviewImportRun
    {
        $provider = $this->reviewClient->import($run->provider_import_id);
        $status = $this->normalizeStatus($provider['status'] ?? $run->status);

        $run->update([
            'status' => $status,
            'reviews_imported' => (int) ($provider['reviewsImported'] ?? $run->reviews_imported),
            'error' => $provider['error'] ?? null,
            'rate_limit_reset_at' => $this->dateOrNull($provider['rateLimitResetAt'] ?? null),
            'started_at' => $this->dateOrNull($provider['startedAt'] ?? null) ?? $run->started_at,
            'completed_at' => $this->dateOrNull($provider['completedAt'] ?? null),
            'metadata' => array_merge($run->metadata ?? [], [
                'latest_provider_import' => $provider,
            ]),
        ]);

        if ($status === BundleReviewImportStatus::COMPLETED) {
            $this->reconcileReviews($run);
        }

        return $run->refresh();
    }

    public function reconcileCompleted(BundleReviewImportRun $run): int
    {
        $reviewPage = $this->reviewClient->reviews([
            'teamId' => $run->external_team_id,
            'limit' => 100,
            'offset' => 0,
        ]);

        $run->update([
            'quota_limit' => $reviewPage['limit'] ?? null,
            'quota_remaining' => $reviewPage['remainingCapacity'] ?? null,
        ]);

        return $this->persistMappings($run, $reviewPage['reviews'] ?? []);
    }

    private function reconcileReviews(BundleReviewImportRun $run): void
    {
        $reviewPage = $this->reviewClient->reviews([
            'teamId' => $run->external_team_id,
            'limit' => 100,
            'offset' => 0,
        ]);

        $run->update([
            'quota_limit' => $reviewPage['limit'] ?? null,
            'quota_remaining' => $reviewPage['remainingCapacity'] ?? null,
        ]);

        $this->persistMappings($run, $reviewPage['reviews'] ?? []);
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     */
    private function persistMappings(BundleReviewImportRun $run, array $reviews): int
    {
        $created = 0;

        foreach ($reviews as $review) {
            $externalReviewId = (string) ($review['externalReviewId'] ?? '');
            $reviewLocation = $this->locationComponent($externalReviewId);
            $destinationLocation = $this->locationComponent((string) $run->external_destination_id);

            if ($externalReviewId === '' || $reviewLocation === null || $reviewLocation !== $destinationLocation) {
                continue;
            }

            $mapping = ReviewProviderMapping::query()->updateOrCreate(
                [
                    'provider' => 'bundlesocial',
                    'provider_team_id' => $run->external_team_id,
                    'provider_review_id' => (string) ($review['id'] ?? ''),
                ],
                [
                    'tenant_id' => $run->tenant_id,
                    'location_id' => $run->location_id,
                    'bundle_review_import_run_id' => $run->id,
                    'provider_workspace_id' => $run->social_workspace_id,
                    'provider_social_account_id' => $review['socialAccountId'] ?? $run->provider_social_account_id,
                    'external_review_id' => $externalReviewId,
                    'external_destination_id' => $run->external_destination_id,
                    'verification_method' => 'EXACT',
                    'verified_at' => now(),
                    'status' => ReviewProviderMappingStatus::ELIGIBLE,
                    'metadata' => array_merge($review, [
                        'source' => 'bundle_google_review_import',
                    ]),
                ],
            );

            if ($mapping->wasRecentlyCreated) {
                $created++;
            }
        }

        return $created;
    }

    private function locationComponent(?string $resourceName): ?string
    {
        if (! is_string($resourceName)) {
            return null;
        }

        if (preg_match('#/locations/([^/]+)(?:/|$)#', $resourceName, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function normalizeStatus(?string $status): string
    {
        return match (strtoupper((string) $status)) {
            'COMPLETED' => BundleReviewImportStatus::COMPLETED,
            'FAILED' => BundleReviewImportStatus::FAILED,
            'RATE_LIMITED' => BundleReviewImportStatus::RATE_LIMITED,
            'FETCHING_REVIEWS' => BundleReviewImportStatus::RUNNING,
            'PENDING' => BundleReviewImportStatus::PENDING,
            default => BundleReviewImportStatus::PENDING,
        };
    }

    private function dateOrNull(mixed $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withWorkspaceLock($workspace, callable $callback): mixed
    {
        $lock = Cache::lock('greplio:bundle-social:review-import:workspace:'.$workspace->id, 120);

        if (! $lock->get()) {
            throw new SocialRoutingException('Review import workspace is busy. Try again.');
        }

        try {
            return $callback();
        } catch (Throwable $exception) {
            if ($exception instanceof SocialRoutingException || $exception instanceof BundleSocialClientException) {
                throw $exception;
            }

            throw new BundleSocialClientException($exception->getMessage(), 0, $exception);
        } finally {
            $lock->release();
        }
    }
}
