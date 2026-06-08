<?php

namespace Tests\Feature;

use App\Models\BusinessProfileSnapshot;
use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationSeoSnapshot;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessUpdatesProvider;
use App\Services\Greplio\LocationSeoSnapshotService;
use App\Services\Greplio\ReviewProviders\ReviewProviderNotReadyException;
use Illuminate\Support\Facades\Http;

class LocationSeoSnapshotServiceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.dataforseo.login', 'dataforseo-login');
        config()->set('services.dataforseo.password', 'dataforseo-password');
        config()->set('services.dataforseo.base_url', 'https://api.dataforseo.test');
        Http::preventStrayRequests();
    }

    public function test_dataforseo_business_updates_task_post_and_task_get_are_implemented_and_normalized(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Austin', 'state' => 'TX']);
        ExternalLocationIdentity::factory()->create(['location_id' => $location->id, 'cid' => '2758874712241637663']);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_updates/task_post' => Http::response([
                'status_code' => 20000,
                'tasks' => [['id' => 'updates-task-1', 'status_code' => 20100]],
            ]),
        ]);

        try {
            app(DataForSeoBusinessUpdatesProvider::class)->fetchPosts($location);
        } catch (ReviewProviderNotReadyException $exception) {
            $this->assertSame('updates-task-1', $exception->taskId);
        }

        $clientSource = file_get_contents(app_path('Services/Greplio/ReviewProviders/DataForSeo/DataForSeoClient.php'));
        $this->assertStringContainsString('/v3/business_data/google/my_business_updates/task_post', $clientSource);
        $this->assertStringContainsString('/v3/business_data/google/my_business_updates/task_get/', $clientSource);

        Http::fake([
            'https://api.dataforseo.test/v3/business_data/google/my_business_updates/task_get/updates-task-1' => Http::response([
                'status_code' => 20000,
                'tasks' => [[
                    'status_code' => 20000,
                    'result' => [[
                        'items' => [[
                            'post_id' => 'post-1',
                            'post_text' => 'Real public post',
                            'post_date' => '2026-06-01',
                            'url' => 'https://business.google.com/post/1',
                            'images' => ['https://images.example/one.jpg'],
                            'post_type' => 'update',
                        ]],
                    ]],
                ]],
            ]),
        ]);

        $posts = app(DataForSeoBusinessUpdatesProvider::class)->fetchPosts($location, null, ['task_id' => 'updates-task-1']);

        $this->assertCount(1, $posts);
        $this->assertSame('Real public post', $posts[0]['post_text']);
        $this->assertSame(1, $posts[0]['image_count']);
        $this->assertArrayHasKey('raw_safe_hash', $posts[0]);
        $this->assertArrayNotHasKey('images_url', $posts[0]);
    }

    public function test_snapshot_uses_business_profile_values_photo_signals_and_posts(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        BusinessProfileSnapshot::factory()->create([
            'location_id' => $location->id,
            'primary_category' => 'Coffee shop',
            'additional_categories' => ['Cafe'],
            'description' => null,
            'main_image_url' => null,
            'total_photos' => 2,
            'rating' => 4.7,
            'review_count' => 120,
        ]);
        LocationBusinessPost::factory()->create([
            'location_id' => $location->id,
            'post_date' => now()->subDays(40),
        ]);

        $snapshot = app(LocationSeoSnapshotService::class)->buildSnapshot($location);

        $this->assertSame($tenant->id, $snapshot->tenant_id);
        $this->assertSame(1, $snapshot->posts_count);
        $this->assertFalse($snapshot->main_image_present);
        $this->assertSame(2, $snapshot->total_photos);
        $this->assertSame(4.7, $snapshot->rating);
        $this->assertSame(120, $snapshot->review_count);
        $this->assertContains('Coffee shop', $snapshot->categories);
        $this->assertContains('business_description', $snapshot->missing_profile_fields);
        $this->assertContains('main_image', $snapshot->missing_profile_fields);
        $this->assertLessThan(100, $snapshot->profile_completeness_score);
    }

    public function test_sync_command_dry_run_writes_nothing(): void
    {
        $tenant = $this->createTenant();
        Location::factory()->create(['tenant_id' => $tenant->id]);
        $before = LocationSeoSnapshot::query()->count();

        $this->artisan('greplio:sync-location-seo-data --tenant-id='.$tenant->id.' --dry-run')
            ->assertExitCode(0);

        $this->assertSame($before, LocationSeoSnapshot::query()->count());
    }
}
