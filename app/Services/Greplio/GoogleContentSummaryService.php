<?php

namespace App\Services\Greplio;

use App\Models\LocationContentIdea;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\BundleGooglePostPublisher;

/**
 * Lightweight scoped counts for the Google Content landing page.
 *
 * All counts respect tenant + location access. No provider/API calls.
 */
class GoogleContentSummaryService
{
    public function __construct(private readonly LocationAccessService $locationAccess) {}

    /**
     * @return array{
     *   sources: array{available: int, use_soon: int},
     *   suggestions: array{best: int, needs_verification: int},
     *   posts: array{drafts: int, ready: int, scheduled: int, published: int}
     * }
     */
    public function summary(Tenant $tenant, User $user): array
    {
        $locationIds = $this->locationAccess->accessibleLocationIds($user, $tenant);

        $sourceQuery = LocationContentIdea::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('location_id', $locationIds);

        $suggestionQuery = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->where('suggestion_type', '!=', 'event_post_draft')
            ->whereIn('location_id', $locationIds);

        $postQuery = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('suggestion_type', LocationSeoSuggestion::POST_TYPES)
            ->whereIn('location_id', $locationIds);

        return [
            'sources' => [
                'available' => (clone $sourceQuery)
                    ->where('status', LocationContentIdea::STATUS_AVAILABLE)
                    ->where(function ($q): void {
                        $q->whereNull('active_until')->orWhereDate('active_until', '>=', today());
                    })
                    ->count(),
                'use_soon' => (clone $sourceQuery)
                    ->where('priority', LocationContentIdea::PRIORITY_USE_SOON)
                    ->where('status', LocationContentIdea::STATUS_AVAILABLE)
                    ->count(),
            ],
            'suggestions' => [
                'best' => (clone $suggestionQuery)
                    ->whereIn('status', ['suggested', 'needs_verification'])
                    ->count(),
                'needs_verification' => (clone $suggestionQuery)
                    ->where('status', 'needs_verification')
                    ->count(),
            ],
            'posts' => [
                'drafts' => (clone $postQuery)
                    ->whereIn('publish_status', [null, BundleGooglePostPublisher::STATUS_DRAFT])
                    ->count(),
                'ready' => (clone $postQuery)
                    ->where('publish_status', BundleGooglePostPublisher::STATUS_READY)
                    ->count(),
                'scheduled' => (clone $postQuery)
                    ->where('publish_status', BundleGooglePostPublisher::STATUS_SCHEDULED)
                    ->count(),
                'published' => (clone $postQuery)
                    ->where('publish_status', BundleGooglePostPublisher::STATUS_PUBLISHED)
                    ->count(),
            ],
        ];
    }

}
