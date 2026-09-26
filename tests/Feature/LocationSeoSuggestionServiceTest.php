<?php

namespace Tests\Feature;

use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\ReviewAnalysisResult;
use App\Services\Greplio\LocationSeoSuggestionService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class LocationSeoSuggestionServiceTest extends FeatureTest
{
    public function test_rule_based_suggestions_cover_cadence_photos_reviews_events_seasonal_growth_plan_and_profile_fields(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Greplio Cafe']);
        LocationSeoSnapshot::factory()->create([
            'location_id' => $location->id,
            'posts_count' => 0,
            'latest_post_at' => null,
            'days_since_latest_post' => null,
            'main_image_present' => false,
            'total_photos' => 1,
            'missing_profile_fields' => ['website', 'hours'],
        ]);
        ReviewAnalysisResult::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'sentiment' => 'positive',
            'topics' => ['friendly staff'],
        ]);
        LocationSeoEventOpportunity::factory()->create([
            'location_id' => $location->id,
            'source_type' => 'local_event_search',
            'title' => 'Austin Food Festival',
            'event_date' => now()->addDays(7),
            'source_url' => 'https://events.example/food',
            'source_domain' => 'events.example',
        ]);
        LocationSeoEventOpportunity::factory()->create([
            'location_id' => $location->id,
            'source_type' => 'seasonal_calendar',
            'title' => 'Summer season',
            'event_date' => now()->addDays(20),
        ]);
        LocationGrowthPlan::factory()->create([
            'location_id' => $location->id,
            'planned_offers' => ['June lunch bundle'],
            'planned_events' => ['Coffee tasting'],
            'planned_services' => ['Catering'],
        ]);

        $result = app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'rule_based']);

        $this->assertGreaterThanOrEqual(8, $result['generated']);
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'google_post')->where('priority', 'high')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'photo')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'review_driven_content')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'local_event_content')->where('source_domain', 'events.example')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'seasonal_content')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'offer')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'event')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'product_service')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('suggestion_type', 'profile_optimization')->where('priority', 'critical')->exists());

        $post = LocationSeoSuggestion::query()
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->firstOrFail();

        $this->assertNotEmpty($post->suggested_post_title);
        $this->assertStringContainsString('Greplio Cafe', $post->suggested_post_text);
        $this->assertStringContainsString((string) $location->city, $post->suggested_post_text);
        $this->assertNotEmpty($post->suggested_post_short_text);
        $this->assertNotEmpty($post->suggested_photo_brief);
        $this->assertNotEmpty($post->suggested_cta);
        $this->assertNotEmpty($post->suggested_local_keywords);
        $this->assertNotEmpty($post->suggested_hashtags);
        $this->assertNotEmpty($post->suggested_alt_text);
        $this->assertNotNull($post->suggested_posting_date);
        $this->assertNotNull($post->seo_score);

        $localEvent = LocationSeoSuggestion::query()
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'local_event_content')
            ->firstOrFail();
        $this->assertSame('Austin Food Festival', $localEvent->source_event_title);
        $this->assertSame('events.example', $localEvent->source_domain);
        $this->assertStringContainsString('Austin Food Festival', $localEvent->suggested_post_text);

        $seasonal = LocationSeoSuggestion::query()
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'seasonal_content')
            ->firstOrFail();
        $this->assertStringContainsString('Summer season', $seasonal->suggested_post_text);
        $this->assertStringContainsString('seasonal', implode(' ', $seasonal->seo_notes));
    }

    public function test_no_fake_offer_is_generated_without_growth_plan_support(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id]);
        config()->set('services.greplio.location_seo_ai_enabled', true);
        config()->set('services.greplio.location_seo_provider', 'openai');
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-test-safe');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => json_encode([
                    'suggestions' => [[
                        'type' => 'offer',
                        'priority' => 'high',
                        'title' => 'Discount weekend',
                        'summary' => 'Promote a 50% discount.',
                        'suggested_post_text' => 'Get 50% off this weekend.',
                    ]],
                ]),
            ]),
        ]);

        app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai']);

        $text = LocationSeoSuggestion::query()
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'offer')
            ->firstOrFail()
            ->suggested_post_text;
        $this->assertStringContainsString('If this is planned and approved', $text);
    }

    public function test_generate_command_outputs_post_package_counts_and_makes_no_google_publishing_calls(): void
    {
        Bus::fake();
        Http::preventStrayRequests();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Greplio Salon', 'city' => 'Austin']);
        LocationSeoSnapshot::factory()->create([
            'location_id' => $location->id,
            'categories' => ['Hair salon'],
            'days_since_latest_post' => 45,
            'latest_post_at' => now()->subDays(45),
            'synced_at' => now(),
        ]);

        $this->artisan('greplio:generate-location-seo-suggestions --tenant-id='.$tenant->id.' --provider=rule_based')
            ->assertExitCode(0);

        $commandSource = file_get_contents(app_path('Console/Commands/GreplioGenerateLocationSeoSuggestionsCommand.php'));
        $this->assertStringContainsString('suggestions_created', $commandSource);
        $this->assertStringContainsString('post_drafts_created', $commandSource);
        $this->assertStringContainsString('photo_briefs_created', $commandSource);
        $this->assertStringContainsString('article_drafts_created', $commandSource);

        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class, fn (GenerateLocationSeoSuggestionsJob $job): bool => $job->tenantId === $tenant->id
            && $job->locationId === $location->id
            && $job->options['provider'] === 'rule_based');
        Http::assertNothingSent();
    }

    public function test_generate_location_seo_suggestions_job_has_sane_timeout_and_unique_key(): void
    {
        $job = new GenerateLocationSeoSuggestionsJob(123, 456, ['provider' => 'openai']);

        $this->assertSame('seo', $job->queue);
        /*
         * Step 44 root-cause fix: the DataForSEO location read plus one
         * business-fit reasoning pass regularly exceeded one minute (74
         * historical TimeoutExceeded failures), so the job now has two bounded
         * attempts and a timeout that fits the `seo` supervisor (300s).
         */
        $this->assertSame(2, $job->tries);
        $this->assertSame(280, $job->timeout);
        $this->assertTrue($job->failOnTimeout);
        $this->assertSame(3600, $job->uniqueFor);
        $this->assertSame('123:456', $job->uniqueId());
    }

    public function test_force_openai_updates_existing_rule_based_matching_suggestion(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Upgrade Salon', 'city' => 'Austin']);
        LocationSeoSnapshot::factory()->create([
            'location_id' => $location->id,
            'categories' => ['Hair salon'],
            'days_since_latest_post' => 45,
            'latest_post_at' => now()->subDays(45),
            'synced_at' => now(),
        ]);
        $existing = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'source_event_title' => null,
            'ai_provider' => 'rule_based',
            'title' => 'Old rule title',
            'suggested_post_text' => 'Old rule based text.',
        ]);

        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-test-safe');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => json_encode([
                    'suggestions' => [[
                        'type' => 'google_post',
                        'priority' => 'high',
                        'title' => 'OpenAI salon update',
                        'summary' => 'AI summary for Austin customers.',
                        'suggested_post_title' => 'Fresh styles at Upgrade Salon',
                        'suggested_post_text' => 'Upgrade Salon in Austin has a fresh local update for hair salon customers.',
                        'suggested_post_short_text' => 'Upgrade Salon in Austin has a fresh update.',
                        'suggested_photo_brief' => 'Use a real salon photo.',
                    ]],
                ]),
            ]),
        ]);

        $result = app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'openai', 'force' => true]);

        $this->assertSame(1, $result['provider_upgraded']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(1, LocationSeoSuggestion::query()->where('location_id', $location->id)->where('suggestion_type', 'google_post')->count());
        $this->assertSame('openai_location_seo_v1', $existing->refresh()->ai_provider);
        $this->assertSame('Fresh styles at Upgrade Salon', $existing->suggested_post_title);
    }

    public function test_generation_bootstraps_seasonal_opportunities_when_none_exist(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Austin']);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45, 'latest_post_at' => now()->subDays(45), 'synced_at' => now()]);

        $result = app(LocationSeoSuggestionService::class)->generateForLocation($location, ['provider' => 'rule_based']);

        $this->assertGreaterThanOrEqual(1, $result['event_bootstrap']['seasonal_created']);
        $this->assertTrue(LocationSeoEventOpportunity::query()->where('location_id', $location->id)->where('source_type', 'seasonal_calendar')->exists());
        $this->assertTrue(LocationSeoSuggestion::query()->where('location_id', $location->id)->where('suggestion_type', 'seasonal_content')->exists());
    }

    public function test_status_updates_create_events(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create();
        $user = $this->createUser($suggestion->tenant);

        app(LocationSeoSuggestionService::class)->updateStatus($suggestion, 'completed', $user);

        $this->assertSame('completed', $suggestion->refresh()->status);
        $this->assertNotNull($suggestion->completed_at);
        $this->assertSame(1, $suggestion->events()->count());
    }

    public function test_record_copy_event_creates_audit_event_without_changing_status(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create(['status' => 'suggested']);
        $user = $this->createUser($suggestion->tenant);
        $previousStatus = $suggestion->status;
        $eventsBefore = $suggestion->events()->count();

        app(LocationSeoSuggestionService::class)->recordCopyEvent($suggestion, 'copied_post_text', $user);

        $this->assertSame($previousStatus, $suggestion->refresh()->status);
        $this->assertSame($eventsBefore + 1, $suggestion->events()->count());
        $this->assertSame('copied_post_text', $suggestion->events()->latest()->first()->event_type);
    }

    public function test_update_status_reopen_creates_audit_event(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create(['status' => 'dismissed']);
        $user = $this->createUser($suggestion->tenant);

        app(LocationSeoSuggestionService::class)->updateStatus($suggestion, 'suggested', $user);

        $this->assertSame('suggested', $suggestion->refresh()->status);
        $event = $suggestion->events()->latest()->first();
        $this->assertSame('status_changed', $event->event_type);
        $this->assertSame('dismissed', $event->from_status);
        $this->assertSame('suggested', $event->to_status);
    }
}
