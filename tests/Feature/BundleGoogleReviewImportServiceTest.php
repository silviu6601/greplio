<?php

namespace Tests\Feature;

use App\Constants\BundleReviewImportStatus;
use App\Constants\SocialPlatform;
use App\Models\Location;
use App\Models\ReviewProviderMapping;
use App\Services\Greplio\BundleSocial\ArrayBundleSocialClient;
use App\Services\Greplio\BundleSocial\BundleGoogleReviewImportService;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialWorkspaceService;
use Illuminate\Support\Facades\Http;

class BundleGoogleReviewImportServiceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('greplio.auto_setup_sync_enabled', false);
    }

    public function test_completed_import_persists_exact_review_mapping(): void
    {
        $location = Location::factory()->create();
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);
        $channelId = 'accounts/test/locations/dest-'.fake()->unique()->uuid();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user',
            'accounts/test',
            [['id' => $channelId, 'name' => 'Business A']],
            $channelId,
        );
        $service = app(SocialConnectionService::class);
        $service->reconcileWorkspace($workspace);
        $connection = $workspace->connections()->first();
        $destination = $connection->destinations()->firstOrFail();
        $binding = $service->mapDestination($destination, $location);
        $service->verifyBinding($binding);

        Http::fake([
            'api.bundle.social/api/v1/misc/google-business/reviews/import' => Http::response([
                'id' => 'import-exact-1',
                'teamId' => $workspace->external_team_id,
                'socialAccountId' => $connection->external_social_account_id,
                'requestedCount' => 100,
                'status' => 'COMPLETED',
                'reviewsImported' => 1,
                'error' => null,
                'startedAt' => now()->toISOString(),
                'completedAt' => now()->toISOString(),
            ], 201),
            'api.bundle.social/api/v1/misc/google-business/reviews/import/import-exact-1' => Http::response([
                'id' => 'import-exact-1',
                'teamId' => $workspace->external_team_id,
                'socialAccountId' => $connection->external_social_account_id,
                'status' => 'COMPLETED',
                'reviewsImported' => 1,
            ]),
            'api.bundle.social/api/v1/misc/google-business/reviews*' => Http::response([
                'reviews' => [[
                    'id' => 'bundle-review-1',
                    'teamId' => $workspace->external_team_id,
                    'socialAccountId' => $connection->external_social_account_id,
                    'externalReviewId' => $channelId.'/reviews/google-review-1',
                    'reviewerDisplayName' => 'Real Reviewer',
                    'starRating' => 'FIVE',
                    'comment' => 'Great experience',
                ]],
                'total' => 1,
                'limit' => 200,
                'remainingCapacity' => 199,
            ]),
        ]);

        $run = app(BundleGoogleReviewImportService::class)->start($location, 100);
        $run = app(BundleGoogleReviewImportService::class)->reconcile($run);

        $this->assertSame(BundleReviewImportStatus::COMPLETED, $run->status);
        $this->assertSame(1, ReviewProviderMapping::query()->where('location_id', $location->id)->count());
        $this->assertDatabaseHas('review_provider_mappings', [
            'location_id' => $location->id,
            'provider_review_id' => 'bundle-review-1',
            'external_review_id' => $channelId.'/reviews/google-review-1',
            'verification_method' => 'EXACT',
            'status' => 'eligible',
        ]);
    }

    public function test_repeated_reconcile_does_not_duplicate_mapping(): void
    {
        $location = Location::factory()->create();
        $client = new ArrayBundleSocialClient;
        $this->app->instance(BundleSocialClientInterface::class, $client);
        $channelId = 'accounts/test/locations/dest-'.fake()->unique()->uuid();
        $workspace = app(SocialWorkspaceService::class)->ensurePrimaryWorkspace($location);
        $client->addConnectedAccount(
            $workspace->external_team_id,
            SocialPlatform::GOOGLE_BUSINESS,
            'google-user',
            'accounts/test',
            [['id' => $channelId, 'name' => 'Business A']],
            $channelId,
        );
        $service = app(SocialConnectionService::class);
        $service->reconcileWorkspace($workspace);
        $connection = $workspace->connections()->first();
        $destination = $connection->destinations()->firstOrFail();
        $binding = $service->mapDestination($destination, $location);
        $service->verifyBinding($binding);

        Http::fake([
            'api.bundle.social/*' => Http::response([
                'id' => 'import-exact-2',
                'teamId' => $workspace->external_team_id,
                'socialAccountId' => $connection->external_social_account_id,
                'status' => 'COMPLETED',
                'reviewsImported' => 1,
                'reviews' => [[
                    'id' => 'bundle-review-2',
                    'teamId' => $workspace->external_team_id,
                    'socialAccountId' => $connection->external_social_account_id,
                    'externalReviewId' => $channelId.'/reviews/google-review-2',
                ]],
                'total' => 1,
                'limit' => 200,
                'remainingCapacity' => 199,
            ]),
        ]);

        $importService = app(BundleGoogleReviewImportService::class);
        $run = $importService->start($location, 100);
        $importService->reconcile($run);
        $importService->reconcile($run->refresh());

        $this->assertSame(1, ReviewProviderMapping::query()
            ->where('provider_review_id', 'bundle-review-2')
            ->count());
    }
}
