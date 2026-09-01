<?php

namespace App\Services\Greplio\ReviewProviders;

use App\Constants\ReputationSource;
use App\Constants\ReputationSourceCapability;
use App\Services\Greplio\ReviewProviders\Contracts\ReviewProviderInterface;
use InvalidArgumentException;

/**
 * Step 14A — canonical review source registry.
 *
 * Maps source slugs → provider adapter + explicit capabilities. Google stays
 * the primary action channel; V1 external sources are READ / INTELLIGENCE
 * FIRST (read-only).
 */
class ReviewSourceRegistry
{
    /**
     * @var array<string, array{class: class-string<ReviewProviderInterface>, source: string, capabilities: array<int, string>}>
     */
    private const PROVIDERS = [
        'dataforseo' => [
            'class' => DataForSeo\DataForSeoReviewProvider::class,
            'source' => ReputationSource::GOOGLE,
            'capabilities' => [
                ReputationSourceCapability::CAN_READ_REVIEWS,
                ReputationSourceCapability::CAN_READ_RATING,
                ReputationSourceCapability::CAN_READ_TOTAL_REVIEW_COUNT,
                ReputationSourceCapability::CAN_READ_OWNER_REPLY,
                ReputationSourceCapability::CAN_INCREMENTALLY_SYNC,
                ReputationSourceCapability::CAN_REPLY,
                ReputationSourceCapability::CAN_REPORT_REVIEW,
            ],
        ],
        'yelp' => [
            'class' => Yelp\YelpReviewProvider::class,
            'source' => ReputationSource::YELP,
            'capabilities' => [
                ReputationSourceCapability::CAN_READ_REVIEWS,
                ReputationSourceCapability::CAN_READ_RATING,
                ReputationSourceCapability::CAN_READ_TOTAL_REVIEW_COUNT,
                ReputationSourceCapability::CAN_READ_OWNER_REPLY,
                ReputationSourceCapability::CAN_INCREMENTALLY_SYNC,
            ],
        ],
        'fake' => [
            'class' => FakeReviewProvider::class,
            'source' => ReputationSource::FAKE,
            'capabilities' => [
                ReputationSourceCapability::CAN_READ_REVIEWS,
                ReputationSourceCapability::CAN_READ_RATING,
                ReputationSourceCapability::CAN_READ_TOTAL_REVIEW_COUNT,
                ReputationSourceCapability::CAN_INCREMENTALLY_SYNC,
            ],
        ],
    ];

    /**
     * @return array<int, string>
     */
    public function capabilitiesFor(string $providerSlug): array
    {
        return self::PROVIDERS[$providerSlug]['capabilities'] ?? [];
    }

    public function sourceFor(string $providerSlug): string
    {
        return self::PROVIDERS[$providerSlug]['source'] ?? $providerSlug;
    }

    public function providerFor(string $providerSlug): ReviewProviderInterface
    {
        $entry = self::PROVIDERS[$providerSlug] ?? null;
        if ($entry === null) {
            throw new InvalidArgumentException('Unsupported review provider: '.$providerSlug);
        }

        return app($entry['class']);
    }

    /**
     * @return array<int, string>
     */
    public function supportedProviderSlugs(): array
    {
        return array_keys(self::PROVIDERS);
    }

    /**
     * Adapter slugs that serve a given source (e.g., 'dataforseo' serves Google).
     *
     * @return array<int, string>
     */
    public function providerSlugsForSource(string $source): array
    {
        return collect(self::PROVIDERS)->filter(fn (array $entry): bool => $entry['source'] === $source)->keys()->all();
    }

    public function isEnabled(string $providerSlug): bool
    {
        return match ($providerSlug) {
            'dataforseo' => true,
            'yelp' => (bool) config('services.greplio.reputation_sources.yelp.enabled', false),
            'fake' => (bool) config('services.greplio.reputation_sources.fake.enabled', false),
            default => false,
        };
    }
}
