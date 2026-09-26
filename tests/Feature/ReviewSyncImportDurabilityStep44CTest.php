<?php

namespace Tests\Feature;

use App\Constants\LocationStatus;
use App\Constants\ReviewSyncStatus;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewSyncRun;
use App\Services\Greplio\ReviewIntelligenceService;
use App\Services\Greplio\ReviewProviders\FakeReviewProvider;
use App\Services\Greplio\ReviewSyncService;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * Step 44C — imported review truth must never depend on AI enrichment.
 *
 * Root cause this protects: enrichment (intelligence analysis / reply-draft
 * generation) used to run inside the review upsert transaction. A 10-review page
 * exceeded the sync job timeout, the worker was killed mid-transaction and every
 * imported review of that page was rolled back — the Berăria Veche defect where
 * reviews were generated and then discarded (runs 550/553).
 */
class ReviewSyncImportDurabilityStep44CTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
        Queue::fake();
    }

    public function test_imported_reviews_survive_a_failing_ai_enrichment_step(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        $this->mock(ReviewIntelligenceService::class, function ($mock): void {
            $mock->shouldReceive('analyze')->andThrow(new RuntimeException('ai provider unavailable'));
        });

        $run = app(ReviewSyncService::class)->sync($location, new FakeReviewProvider);

        $this->assertSame(ReviewSyncStatus::COMPLETED, $run->status);
        $this->assertGreaterThan(
            0,
            Review::query()->where('location_id', $location->id)->count(),
            'imported reviews must be persisted even when AI enrichment fails',
        );
        $this->assertNotNull(ReviewSyncRun::query()->find($run->id)?->finished_at);
    }

    public function test_resyncing_the_same_provider_page_does_not_duplicate_reviews(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'status' => LocationStatus::ACTIVE,
        ]);

        $provider = new FakeReviewProvider;
        app(ReviewSyncService::class)->sync($location, $provider);
        $afterFirst = Review::query()->where('location_id', $location->id)->count();

        app(ReviewSyncService::class)->sync($location, $provider);
        $afterSecond = Review::query()->where('location_id', $location->id)->count();

        $this->assertGreaterThan(0, $afterFirst);
        $this->assertSame($afterFirst, $afterSecond, 'a re-sync must not duplicate review rows');
    }
}
