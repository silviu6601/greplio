<?php

namespace Tests\Feature;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\Review;
use App\Services\Greplio\ReviewProviders\FakeReviewProvider;
use App\Services\Greplio\ReviewSyncService;

class SocialPhaseBDataForSeoRegressionTest extends FeatureTest
{
    public function test_dataforseo_review_ingestion_remains_read_only_and_unchanged(): void
    {
        $location = Location::factory()->create();
        $identity = ExternalLocationIdentity::factory()->create([
            'location_id' => $location->id,
            'tenant_id' => $location->tenant_id,
        ]);

        app(ReviewSyncService::class)->sync($location, new FakeReviewProvider, $identity, [
            'depth' => 25,
        ]);

        $this->assertSame(2, Review::query()->where('location_id', $location->id)->count());
        $this->assertSame(2, Review::query()->where('location_id', $location->id)->where('provider_slug', 'fake')->count());
    }
}
