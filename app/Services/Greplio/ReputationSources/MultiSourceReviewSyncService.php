<?php

namespace App\Services\Greplio\ReputationSources;

use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Models\Location;
use App\Models\ReputationSourceLocation;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;
use App\Services\Greplio\ReviewProviders\ReviewSourceRegistry;
use Throwable;

/**
 * Step 14A — canonical multi-source review sync.
 *
 * Provider adapter → normalize → canonical review persistence → existing
 * analysis systems. Idempotent by (tenant, provider, external_review_id);
 * per-location failure isolation; tenant-wide auth failures recorded as a
 * bounded source-connection state, never per-location exceptions.
 */
class MultiSourceReviewSyncService
{
    public function __construct(
        private readonly ReviewSourceRegistry $registry,
        private readonly MultiSourceReviewNormalizer $normalizer,
        private readonly GreplioTrustRecordService $trust,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function syncForLocation(Tenant $tenant, Location $location, string $source, array $options = []): array
    {
        $mapping = ReputationSourceLocation::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('source', $source)
            ->first();

        if ($mapping === null || ! in_array($mapping->status, ['matched', 'active'], true)) {
            return ['status' => 'not_configured', 'location_id' => (int) $location->id, 'source' => $source, 'reviews_fetched' => 0];
        }

        $providerSlugs = $this->registry->providerSlugsForSource($source);
        $results = ['status' => 'skipped', 'location_id' => (int) $location->id, 'source' => $source, 'reviews_fetched' => 0, 'created' => 0, 'updated' => 0, 'duplicates' => 0];

        foreach ($providerSlugs as $providerSlug) {
            if (! $this->registry->isEnabled($providerSlug)) {
                continue;
            }

            try {
                $provider = $this->registry->providerFor($providerSlug);
                $reviews = $provider->fetchReviews($location, null, [
                    'external_location_id' => $mapping->external_location_id,
                    ...$options,
                ]);

                foreach ($reviews as $providerReview) {
                    if (blank($providerReview['external_review_id'] ?? null)) {
                        $results['duplicates']++;

                        continue;
                    }

                    $attributes = $this->normalizer->toReviewAttributes(
                        $providerReview,
                        (int) $tenant->id,
                        (int) $location->id,
                        $providerSlug,
                        $mapping->external_location_id,
                    );

                    $existing = Review::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('provider_slug', $providerSlug)
                        ->where('external_review_id', $attributes['external_review_id'])
                        ->first();

                    if ($existing !== null) {
                        $attributes['first_seen_at'] = $existing->first_seen_at ?? $attributes['first_seen_at'];
                        $existing->update($attributes);
                        $results['updated']++;
                    } else {
                        Review::query()->create($attributes);
                        $results['created']++;
                    }
                    $results['reviews_fetched']++;
                }

                $mapping->update([
                    'status' => 'active',
                    'last_sync_at' => now(),
                    'last_success_at' => now(),
                    'last_error_code' => null,
                ]);
                $results['status'] = 'completed';

                if ($results['reviews_fetched'] > 0 || $mapping->wasChanged()) {
                    $this->trust->record(
                        $tenant,
                        'external_reputation_sync',
                        GreplioTrustEventType::INTEGRATION_CONFIGURED,
                        (int) $location->id,
                        'reputation_sources',
                        'reputation_source_location',
                        (int) $mapping->id,
                        null,
                        null,
                        GreplioTrustActorType::SYSTEM,
                        null,
                        sprintf('External review source "%s" synced (%d review(s)).', $source, $results['reviews_fetched']),
                    );
                }
            } catch (Throwable $exception) {
                $mapping->update([
                    'last_sync_at' => now(),
                    'last_error_code' => $this->errorCode($exception),
                    'metadata' => array_merge($mapping->metadata ?? [], [
                        'last_error_message' => str($exception->getMessage())->limit(200)->toString(),
                        'auth_failure' => $this->isAuthFailure($exception),
                    ]),
                ]);
                $results['status'] = 'failed';
                $results['error'] = str($exception->getMessage())->limit(200)->toString();
                if ($this->isAuthFailure($exception)) {
                    $this->trust->record(
                        $tenant,
                        'external_reputation_sync',
                        GreplioTrustEventType::SOURCE_CONNECTION_FAILED,
                        (int) $location->id,
                        'reputation_sources',
                        'reputation_source_location',
                        (int) $mapping->id,
                        null,
                        null,
                        GreplioTrustActorType::SYSTEM,
                        null,
                        'External review source needs attention (connection failure).',
                    );
                }
            }
        }

        return $results;
    }

    private function errorCode(Throwable $exception): string
    {
        if ($this->isAuthFailure($exception)) {
            return 'auth_failure';
        }

        return 'provider_error';
    }

    private function isAuthFailure(Throwable $exception): bool
    {
        return str_contains(strtolower($exception->getMessage()), '401')
            || str_contains(strtolower($exception->getMessage()), 'unauthorized')
            || str_contains(strtolower($exception->getMessage()), 'api key');
    }
}
