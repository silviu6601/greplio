<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\LocationContentIdeas\Pages\ListLocationContentIdeas;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages\ListLocationSeoSuggestions;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\LocationSeoSuggestionQueueService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class ContentSuggestionQualityStep51Test extends FeatureTest
{
    use DatabaseTransactions;

    private LocationSeoSuggestionQueueService $queue;

    private GoogleProfileHealthService $health;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
        config()->set('app.teams_enabled', false);
        $this->queue = app(LocationSeoSuggestionQueueService::class);
        $this->health = app(GoogleProfileHealthService::class);
    }

    private function dashboardActor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user];
    }

    // ── Content meta ─────────────────────────────────────────

    public function test_english_cadence_meta_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Start a consistent Google Business Profile posting routine',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $this->assertTrue($this->queue->contentQueue($tenant->id)->isEmpty());
    }

    public function test_romanian_cadence_meta_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Lansează o serie constantă de postări Google',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $this->assertTrue($this->queue->contentQueue($tenant->id)->isEmpty());
    }

    public function test_cadence_evidence_with_actual_topic_remains_content(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Share an August dental-care update',
            'summary' => 'A real patient-facing August topic caused by the stale cadence signal.',
            'status' => 'suggested',
            'suggested_post_text' => 'August dental-care copy.',
            'evidence' => [['source' => 'post_cadence', 'detail' => 'Days since latest post: 60']],
            'generated_at' => now(),
        ]);

        $queue = $this->queue->contentQueue($tenant->id);

        $this->assertSame(1, $queue->count());
        $this->assertStringContainsString('August dental-care', (string) $queue->first()->title);
    }

    public function test_first_post_meta_only_instruction_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach ([
            'Primul post Google pentru vizibilitate locală',
            'Publish a first Google Business Profile welcome post',
            'Publish a first Google Business Profile update',
            'Reia publicarea constantă pe Profilul Companiei',
        ] as $title) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => $title,
                'status' => 'suggested',
                'generated_at' => now(),
            ]);
        }

        $this->assertTrue($this->queue->contentQueue($tenant->id)->isEmpty());
    }

    public function test_cadence_health_signal_remains_on_profile_health(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 0,
            'latest_post_at' => null,
            'days_since_latest_post' => null,
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'no_google_posts');

        $this->assertNotNull($issue);
        $this->assertSame(GoogleProfileHealthService::ACTION_CREATE_GOOGLE_POST, $issue['action_type']);
        $this->assertSame('Publish a current business update', $issue['action']);
    }

    // ── Dedup ────────────────────────────────────────────────

    public function test_equivalent_service_atmosphere_ideas_collapse_per_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach ([
            'Positive review topics include service, food_quality, wait_time, atmosphere, and price.',
            'Positive review topics include service, price, food quality, atmosphere, and location.',
            'Positive topics include service, food quality, wait time, atmosphere, and price.',
        ] as $detail) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'review_driven_content',
                'title' => 'Service and atmosphere-focused Google post',
                'status' => 'suggested',
                'suggested_post_text' => 'Review-informed copy.',
                'evidence' => [['source' => 'review_topics', 'detail' => $detail]],
                'generated_at' => now(),
            ]);
        }

        $this->assertSame(1, $this->queue->contentQueue($tenant->id)->count());
    }

    public function test_genuinely_different_ideas_remain(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach (['booking experience', 'food_quality'] as $detail) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'review_driven_content',
                'title' => 'Review theme: '.$detail,
                'status' => 'suggested',
                'suggested_post_text' => 'Copy.',
                'evidence' => [['source' => 'review_topics', 'detail' => $detail]],
                'generated_at' => now(),
            ]);
        }

        $this->assertSame(2, $this->queue->contentQueue($tenant->id)->count());
    }

    public function test_different_locations_remain_independent(): void
    {
        $tenant = $this->createTenant();
        $first = Location::factory()->create(['tenant_id' => $tenant->id]);
        $second = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach ([$first, $second] as $location) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'review_driven_content',
                'title' => 'Food quality review post',
                'status' => 'suggested',
                'suggested_post_text' => 'Copy.',
                'evidence' => [['source' => 'review_topics', 'detail' => 'food_quality']],
                'generated_at' => now(),
            ]);
        }

        $this->assertSame(2, $this->queue->contentQueue($tenant->id)->count());
    }

    // ── Counts ───────────────────────────────────────────────

    public function test_total_curated_count_correct(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach (['Highlight Sunday brunch', 'Introduce the rooftop experience', 'Explain a signature service'] as $title) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => $title,
                'status' => 'suggested',
                'suggested_post_text' => 'Copy.',
                'generated_at' => now(),
            ]);
        }

        $counts = $this->queue->contentCounts($tenant->id);

        $this->assertSame(3, $counts['best']);
        $this->assertSame(3, $this->queue->contentQueue($tenant->id)->count());
    }

    public function test_ready_now_excludes_verify_first(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Share a service update',
            'status' => 'suggested',
            'suggested_post_text' => 'Copy.',
            'generated_at' => now(),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'seasonal_content',
            'title' => 'Seasonal local note',
            'status' => 'needs_verification',
            'suggested_post_text' => 'Verify copy.',
            'generated_at' => now(),
        ]);

        $counts = $this->queue->contentCounts($tenant->id);

        $this->assertSame(2, $counts['best']);
        $this->assertSame(1, $counts['ready_now']);
        $this->assertSame(1, $counts['verify_first']);
        $this->assertSame($counts['best'], $counts['ready_now'] + $counts['verify_first']);
    }

    public function test_verify_first_count_correct(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach (['Seasonal one', 'Seasonal two'] as $title) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'seasonal_content',
                'title' => $title,
                'status' => 'needs_verification',
                'suggested_post_text' => 'Verify copy.',
                'generated_at' => now(),
            ]);
        }

        $counts = $this->queue->contentCounts($tenant->id);

        $this->assertSame(2, $counts['verify_first']);
        $this->assertSame(0, $counts['ready_now']);
    }

    public function test_counts_match_visible_curated_rows(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        for ($i = 0; $i < 7; $i++) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => "Distinct topic {$i}",
                'status' => 'suggested',
                'suggested_post_text' => 'Copy.',
                'generated_at' => now(),
            ]);
        }

        $counts = $this->queue->contentCounts($tenant->id);

        $this->assertSame($counts['best'], $this->queue->contentQueue($tenant->id)->count());
        $this->assertSame($counts['best'], $counts['ready_now'] + $counts['verify_first']);
    }

    // ── Profile Health ───────────────────────────────────────

    public function test_specific_missing_fields_displayed(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['phone', 'website'],
        ]);

        $issues = $this->health->issuesForTenant($tenant->id);

        $this->assertStringContainsString('Phone number missing', $issues->pluck('title')->implode('|'));
        $this->assertStringContainsString('Website missing', $issues->pluck('title')->implode('|'));
    }

    public function test_generic_incomplete_row_suppressed_when_specific_issues_exist(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['phone'],
            'profile_completeness_score' => 40,
        ]);

        $issues = $this->health->issuesForTenant($tenant->id);

        $this->assertNotNull($issues->firstWhere('code', 'missing-phone'));
        $this->assertNull($issues->firstWhere('code', 'profile_completeness'));
    }

    public function test_generic_incomplete_row_only_when_distinct(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => [],
            'total_photos' => 20,
            'main_image_present' => true,
            'logo_present' => true,
            'posts_count' => 5,
            'days_since_latest_post' => 3,
            'latest_post_at' => now()->subDays(3),
            'synced_at' => now(),
            'profile_completeness_score' => 40,
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'profile_completeness');

        $this->assertNotNull($issue);
        $this->assertSame(GoogleProfileHealthService::ACTION_FIX_IN_GOOGLE, $issue['action_type']);
    }

    public function test_logo_action_says_add_logo(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'logo_present' => false,
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'logo_missing');

        $this->assertNotNull($issue);
        $this->assertSame('Add logo', $issue['action']);
    }

    public function test_photo_action_says_add_photos(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'total_photos' => 2,
            'missing_profile_fields' => [],
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'photos_low');

        $this->assertNotNull($issue);
        $this->assertSame('Add photos', $issue['action']);
    }

    public function test_cadence_action_unchanged(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 0,
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'no_google_posts');

        $this->assertSame('Publish a current business update', $issue['action']);
        $this->assertSame(GoogleProfileHealthService::ACTION_CREATE_GOOGLE_POST, $issue['action_type']);
    }

    public function test_dental_clinic_no_post_issue_absent_when_snapshot_has_post(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 39,
            'latest_post_at' => now()->subDays(1),
            'days_since_latest_post' => 1,
            'missing_profile_fields' => [],
            'profile_completeness_score' => 90,
        ]);

        $issues = $this->health->issuesForTenant($tenant->id);

        $this->assertNull($issues->firstWhere('code', 'no_google_posts'));
        $this->assertNull($issues->firstWhere('code', 'no_recent_google_post'));
    }

    // ── Regression ───────────────────────────────────────────

    public function test_content_suggestions_boots(): void
    {
        $this->dashboardActor();

        Livewire::test(ListLocationSeoSuggestions::class)->assertOk();
    }

    public function test_profile_health_boots(): void
    {
        $this->dashboardActor();

        Livewire::test(GoogleProfileHealth::class)->assertOk();
    }

    public function test_ideas_and_sources_unchanged(): void
    {
        $this->dashboardActor();

        Livewire::test(ListLocationContentIdeas::class)->assertOk();
    }

    public function test_google_posts_handoff_unchanged(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Handoff topic',
            'status' => 'suggested',
            'suggested_post_text' => 'Handoff copy.',
            'generated_at' => now(),
        ]);

        $html = Livewire::test(ListLocationSeoSuggestions::class)->html();

        $this->assertStringContainsString('google-posts/create?suggestion_id='.$suggestion->id, $html);
    }

    public function test_first_real_publishing_path_untouched(): void
    {
        $ref = new \ReflectionClass(BundleGooglePostPublisher::class);

        $this->assertTrue($ref->hasMethod('assertPublishable'));
        $this->assertTrue($ref->hasMethod('publish'));
        $this->assertTrue($ref->hasMethod('reconcile'));
        $this->assertSame('published', BundleGooglePostPublisher::STATUS_PUBLISHED);
    }

    public function test_no_provider_write_during_pages(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['phone'],
        ]);

        Http::preventStrayRequests();

        Livewire::test(ListLocationSeoSuggestions::class)->assertOk();
        Livewire::test(GoogleProfileHealth::class)->assertOk();
    }
}
