<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\CreateGooglePost;
use App\Filament\Dashboard\Resources\GooglePosts\Pages\EditGooglePost;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages\ListLocationSeoSuggestions;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets\LocationSeoActionQueueSummary;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationUserAssignment;
use App\Services\Greplio\GooglePostTextGenerator;
use App\Services\Greplio\LocationSeoSuggestionQueueService;
use App\Services\Greplio\LocationSeoSuggestionService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class LocationSeoSuggestionCurationStep4Test extends FeatureTest
{
    use DatabaseTransactions;

    private LocationSeoSuggestionQueueService $queue;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
        $this->queue = app(LocationSeoSuggestionQueueService::class);
    }

    // ── Curation: limits ─────────────────────────────────────

    public function test_customer_queue_is_limited_to_max_per_location(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        for ($i = 0; $i < 20; $i++) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => "Unique topic {$i}",
                'priority' => 'high',
                'status' => 'suggested',
                'suggested_post_text' => "Copy {$i}.",
                'generated_at' => now()->subMinutes($i),
            ]);
        }

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertLessThanOrEqual(LocationSeoSuggestionQueueService::MAX_PER_LOCATION, $queue->count());
        $this->assertSame(5, $queue->count());
    }

    public function test_customer_queue_returns_fewer_than_max_when_fewer_candidates_exist(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'photo',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Two topics only',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertSame(2, $queue->count());
    }

    public function test_customer_queue_is_empty_when_no_valid_candidates(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'status' => 'dismissed',
            'generated_at' => now(),
        ]);

        $this->assertTrue($this->queue->customerQueue($tenant->id)->isEmpty());
    }

    public function test_customer_queue_ranking_is_deterministic(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        for ($i = 0; $i < 6; $i++) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => "Deterministic topic {$i}",
                'status' => 'suggested',
                'generated_at' => now()->subMinutes($i),
            ]);
        }

        $first = $this->queue->customerQueue($tenant->id)->pluck('id')->all();
        $second = $this->queue->customerQueue($tenant->id)->pluck('id')->all();

        $this->assertSame($first, $second);
    }

    // ── Curation: freshness / lifecycle ──────────────────────

    public function test_stale_suggestions_are_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Ancient topic',
            'status' => 'suggested',
            'generated_at' => now()->subDays(90),
        ]);

        $this->assertTrue($this->queue->customerQueue($tenant->id)->isEmpty());
    }

    public function test_completed_suggestions_are_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'profile_optimization',
            'title' => 'Complete website field',
            'status' => 'completed',
            'generated_at' => now(),
            'evidence' => [['source' => 'business_profile', 'detail' => 'Missing field: website']],
        ]);

        $this->assertTrue($this->queue->customerQueue($tenant->id)->isEmpty());
    }

    public function test_dismissed_suggestions_are_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Dismissed topic',
            'status' => 'dismissed',
            'generated_at' => now(),
        ]);

        $this->assertTrue($this->queue->customerQueue($tenant->id)->isEmpty());
    }

    public function test_past_events_are_excluded(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'title' => 'Plan content for Yesterday Market',
            'source_event_title' => 'Yesterday Market',
            'source_event_date' => now()->subDay()->toDateString(),
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $this->assertTrue($this->queue->customerQueue($tenant->id)->isEmpty());
    }

    public function test_handled_topic_leaves_active_queue(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Sunday brunch',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Sunday brunch post',
            'status' => 'suggested',
            'publish_status' => 'ready',
            'post_source_record_id' => $suggestion->id,
            'generated_at' => now(),
        ]);

        $this->assertTrue($this->queue->customerQueue($tenant->id)->isEmpty());
    }

    // ── Curation: deduplication ──────────────────────────────

    public function test_duplicate_events_collapse_to_one_suggestion(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $titles = [
            ['local_event_content', 'Plan content for International Coffee Day', 'International Coffee Day'],
            ['local_event_content', 'Plan content for Coffee Day', 'Coffee Day'],
            ['seasonal_content', 'Coffee Day seasonal content', 'Coffee Day'],
        ];

        foreach ($titles as [$type, $title, $eventTitle]) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => $type,
                'title' => $title,
                'source_event_title' => $eventTitle,
                'source_event_date' => now()->addDays(5)->toDateString(),
                'status' => 'suggested',
                'generated_at' => now(),
            ]);
        }

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertSame(1, $queue->count());
        $this->assertSame(3, $this->queue->deduplicatedFromCount($queue->first()));
    }

    public function test_duplicate_seasonal_ideas_collapse(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'seasonal_content',
            'title' => 'Autumn market content',
            'source_event_title' => 'Autumn Market',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'seasonal_content',
            'title' => 'Autumn market post idea',
            'source_event_title' => 'Autumn Market',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $this->assertSame(1, $this->queue->customerQueue($tenant->id)->count());
    }

    public function test_duplicate_review_themes_collapse(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach (['rooftop atmosphere', 'rooftop atmosphere'] as $theme) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'review_driven_content',
                'title' => 'Turn recurring review praise into content: '.$theme,
                'status' => 'suggested',
                'generated_at' => now(),
                'evidence' => [['source' => 'review_topics', 'detail' => $theme]],
            ]);
        }

        $this->assertSame(1, $this->queue->customerQueue($tenant->id)->count());
    }

    public function test_duplicate_profile_fixes_collapse(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach (['hours', 'hours', 'website'] as $field) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'profile_optimization',
                'title' => 'Complete missing profile field: '.$field,
                'status' => 'suggested',
                'generated_at' => now(),
                'evidence' => [['source' => 'business_profile', 'detail' => 'Missing field: '.$field]],
            ]);
        }

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertSame(2, $queue->count());
        $hoursSuggestion = $queue->first(fn (LocationSeoSuggestion $s): bool => str_contains((string) $s->title, 'hours'));
        $this->assertSame(2, $this->queue->deduplicatedFromCount(
            $hoursSuggestion
        ));
    }

    public function test_strongest_freshest_evidence_is_retained(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Sunday brunch',
            'priority' => 'low',
            'status' => 'suggested',
            'ai_provider' => 'rule_based',
            'suggested_post_text' => 'Old brunch copy.',
            'generated_at' => now()->subDays(10),
        ]);

        $fresh = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Sunday brunch',
            'priority' => 'high',
            'status' => 'suggested',
            'ai_provider' => 'openai_location_seo_v1',
            'suggested_post_text' => 'Fresh grounded brunch copy.',
            'generated_at' => now(),
            'evidence' => [['source' => 'business_profile', 'detail' => 'brunch hours known']],
        ]);

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertSame(1, $queue->count());
        $this->assertSame($fresh->id, $queue->first()->id);
    }

    public function test_verify_first_is_preserved_for_uncertain_events(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'title' => 'Plan content for Farmers Market',
            'source_event_title' => 'Farmers Market',
            'source_event_date' => null,
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertSame(1, $queue->count());
        $this->assertTrue($this->queue->requiresVerification($queue->first()));
        $this->assertSame('Local opportunity', $this->queue->customerCategoryLabel($queue->first()));
    }

    // ── Curation: ranking evidence ───────────────────────────

    public function test_business_facts_improve_relevance(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationGrowthPlan::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'planned_services' => ['Sunday brunch'],
            'planned_products' => [],
            'planned_offers' => [],
            'planned_events' => [],
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Sunday brunch post',
            'priority' => 'medium',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Unrelated warehouse tour',
            'priority' => 'medium',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertSame(2, $queue->count());
        $this->assertStringContainsString('brunch', (string) $queue->first()->title);
    }

    public function test_ideas_and_sources_improve_relevance(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationContentIdea::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'content' => 'Rooftop atmosphere is our signature.',
            'status' => 'available',
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'review_driven_content',
            'title' => 'Turn recurring review praise into content: rooftop atmosphere',
            'priority' => 'low',
            'status' => 'suggested',
            'generated_at' => now(),
            'evidence' => [['source' => 'review_topics', 'detail' => 'rooftop atmosphere']],
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Random office trivia',
            'priority' => 'medium',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertSame(2, $queue->count());
        $this->assertStringContainsString('rooftop', (string) $queue->first()->title);
    }

    public function test_sources_are_not_blindly_duplicated_into_suggestions(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        for ($i = 0; $i < 20; $i++) {
            LocationContentIdea::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'content' => "Idea {$i} with useful business detail",
                'status' => 'available',
            ]);
        }

        $this->assertTrue($this->queue->customerQueue($tenant->id)->isEmpty());
    }

    public function test_review_themes_are_grounded_without_reviewer_identity(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'review_driven_content',
            'title' => 'Turn recurring review praise into content: rooftop atmosphere',
            'status' => 'suggested',
            'generated_at' => now(),
            'reason' => 'Recurring review topics provide safe, customer-driven content ideas.',
            'evidence' => [['source' => 'review_topics', 'detail' => 'rooftop atmosphere']],
            'summary' => 'Customers regularly mention the rooftop atmosphere in reviews.',
        ]);

        $queue = $this->queue->customerQueue($tenant->id);

        $this->assertSame(1, $queue->count());
        $serialized = json_encode([
            'title' => $queue->first()->title,
            'summary' => $queue->first()->summary,
            'reason' => $queue->first()->reason,
            'evidence' => $queue->first()->evidence,
        ]);

        $this->assertStringNotContainsString('John Doe', $serialized);
        $this->assertStringNotContainsString('reviewer', $serialized);
        $this->assertStringContainsString('rooftop atmosphere', $serialized);
    }

    public function test_profile_improvements_are_curated_with_review_action(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'profile_optimization',
            'title' => 'Complete missing profile field: phone',
            'status' => 'suggested',
            'generated_at' => now(),
            'evidence' => [['source' => 'business_profile', 'detail' => 'Missing field: phone']],
        ]);

        $queue = $this->queue->customerQueue($tenant->id);
        $suggestion = $queue->first();

        $this->assertSame('Profile improvement', $this->queue->customerCategoryLabel($suggestion));
        $this->assertSame('Review suggestion', $this->queue->primaryActionLabel($suggestion));
    }

    public function test_photo_opportunity_is_curated_as_photo_category(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'photo',
            'title' => 'Add current business photos',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $suggestion = $this->queue->customerQueue($tenant->id)->first();

        $this->assertSame('Photo opportunity', $this->queue->customerCategoryLabel($suggestion));
    }

    // ── Curation: counts / scope / isolation ─────────────────

    public function test_customer_counts_use_curated_queue_not_raw_inventory(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        for ($i = 0; $i < 20; $i++) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => "Raw topic {$i}",
                'status' => 'suggested',
                'generated_at' => now(),
            ]);
        }

        $counts = $this->queue->customerCounts($tenant->id);

        $this->assertSame(5, $counts['best']);
        $this->assertSame(5, $counts['post_ideas']);
        $this->assertSame(0, $counts['verify_first']);
        $this->assertNotSame(20, $counts['best']);
    }

    public function test_location_filtering_limits_queue_to_one_location(): void
    {
        $tenant = $this->createTenant();
        $first = Location::factory()->create(['tenant_id' => $tenant->id]);
        $second = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $first->id,
            'suggestion_type' => 'google_post',
            'title' => 'First location topic',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $second->id,
            'suggestion_type' => 'google_post',
            'title' => 'Second location topic',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $queue = $this->queue->customerQueue($tenant->id, $first->id);

        $this->assertSame(1, $queue->count());
        $this->assertSame($first->id, $queue->first()->location_id);
    }

    public function test_permission_scoping_limits_queue_to_accessible_locations(): void
    {
        $tenant = $this->createTenant();
        $visible = Location::factory()->create(['tenant_id' => $tenant->id]);
        $hidden = Location::factory()->create(['tenant_id' => $tenant->id]);

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $visible->id,
            'user_id' => $user->id,
            'assignment_role' => 'location_manager',
        ]);

        foreach ([$visible, $hidden] as $location) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => 'Topic for location '.$location->id,
                'status' => 'suggested',
                'generated_at' => now(),
            ]);
        }

        $queue = $this->queue->customerQueue($tenant->id, null, $user, $tenant);

        $this->assertSame(1, $queue->count());
        $this->assertSame($visible->id, $queue->first()->location_id);
    }

    public function test_tenant_isolation(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'suggestion_type' => 'google_post',
            'title' => 'Tenant A topic',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenantB->id,
            'location_id' => $locationB->id,
            'suggestion_type' => 'google_post',
            'title' => 'Tenant B topic',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $queueA = $this->queue->customerQueue($tenantA->id);

        $this->assertSame(1, $queueA->count());
        $this->assertStringContainsString('Tenant A', (string) $queueA->first()->title);
    }

    // ── Refresh ──────────────────────────────────────────────

    public function test_refresh_does_not_create_duplicate_customer_suggestions(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Refresh Test']);

        $service = app(LocationSeoSuggestionService::class);
        $first = $service->generateForLocation($location, ['provider' => 'rule_based']);
        $firstCount = LocationSeoSuggestion::query()->where('location_id', $location->id)->count();

        $second = $service->generateForLocation($location, ['provider' => 'rule_based']);
        $secondCount = LocationSeoSuggestion::query()->where('location_id', $location->id)->count();

        $this->assertSame(0, $second['created']);
        $this->assertSame($firstCount, $secondCount);
        $this->assertLessThanOrEqual(LocationSeoSuggestionQueueService::MAX_PER_LOCATION, $this->queue->customerQueue($tenant->id)->count());
    }

    // ── Grounding handoff ────────────────────────────────────

    public function test_unsafe_old_copy_does_not_bypass_grounding(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Rooftop Bars NYC']);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Sunday brunch',
            'status' => 'suggested',
            'suggested_post_text' => 'Sunday brunch starts at 10:00. Reserve your table on our website.',
            'generated_at' => now(),
        ]);

        $sanitized = app(GooglePostTextGenerator::class)->sanitizeHandoffCopy($suggestion);

        $this->assertStringContainsString('Sunday brunch', $sanitized);
        $this->assertStringNotContainsString('Reserve your table', $sanitized);
    }

    // ── Page / UI ────────────────────────────────────────────

    public function test_suggestions_page_boots_with_curated_counts_and_table(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        for ($i = 0; $i < 8; $i++) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => "Page topic {$i}",
                'status' => 'suggested',
                'generated_at' => now(),
            ]);
        }

        $component = Livewire::test(ListLocationSeoSuggestions::class)
            ->assertOk()
            ->assertSee('Suggestions');

        $html = $component->html();
        $this->assertStringContainsString('Useful content ideas Greplio found for what you can publish next.', $html);
        $this->assertStringContainsString('google-posts/create?suggestion_id=', $html);

        $widget = Livewire::test(LocationSeoActionQueueSummary::class)->assertOk()->html();
        $this->assertStringContainsString('Best content ideas', $widget);
        $this->assertStringNotContainsString('total active across all runs', $widget);
    }

    public function test_table_is_simplified_for_customers(): void
    {
        $source = file_get_contents((new \ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("label(__('Suggestion'))", $source);
        $this->assertStringContainsString("label(__('Why now'))", $source);
        $this->assertStringNotContainsString("label(__('Fallback reason'))", $source);
        $this->assertStringNotContainsString("label(__('Internal type'))", $source);
        $this->assertStringNotContainsString("label(__('Source/Event'))", $source);
        $this->assertStringContainsString("label(__('More'))", $source);
        $this->assertStringContainsString('createGooglePost', $source);
        $this->assertStringContainsString('reviewSuggestion', $source);
    }

    public function test_positive_empty_state_is_shown(): void
    {
        $source = file_get_contents((new \ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("You're up to date.", $source);
        $this->assertStringContainsString("Greplio doesn't see any important content ideas right now.", $source);
        $this->assertStringContainsString('Add idea or source', $source);
        $this->assertStringContainsString('Create Google post', $source);
    }

    public function test_no_provider_call_on_ordinary_render(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Render safe topic',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        Http::preventStrayRequests();

        Livewire::test(ListLocationSeoSuggestions::class)->assertOk();
        Livewire::test(LocationSeoActionQueueSummary::class)->assertOk();
    }

    // ── Google Posts handoff ─────────────────────────────────

    public function test_suggestion_handoff_prefills_composer_without_ai_call(): void
    {
        [$tenant] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Handoff Location']);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'review_driven_content',
            'title' => 'Turn recurring review praise into content: rooftop atmosphere',
            'status' => 'suggested',
            'suggested_post_text' => 'Customers love the rooftop atmosphere. Visit us this weekend.',
            'language_code' => 'ro',
            'post_image_url' => 'https://example.com/approved-rooftop.jpg',
            'generated_at' => now(),
            'evidence' => [['source' => 'review_topics', 'detail' => 'rooftop atmosphere']],
        ]);

        Http::preventStrayRequests();

        $component = Livewire::withQueryParams(['suggestion_id' => $suggestion->id])
            ->test(CreateGooglePost::class)
            ->assertOk();

        $state = $component->get('data');

        $this->assertSame($location->id, $state['location_id']);
        $this->assertSame($suggestion->id, $state['source_suggestion_id']);
        $this->assertSame('ro', $state['language_code']);
        $this->assertSame('update', $state['post_type']);
        $this->assertStringContainsString('rooftop atmosphere', (string) $state['suggested_post_text']);
        $this->assertSame('https://example.com/approved-rooftop.jpg', $state['post_image_url']);
    }

    public function test_suggestion_handoff_retains_provenance_on_create(): void
    {
        [$tenant] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Provenance Location']);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Sunday brunch',
            'status' => 'suggested',
            'suggested_post_text' => 'Sunday brunch every Sunday from 10:00 to 15:00.',
            'generated_at' => now(),
        ]);

        Livewire::withQueryParams(['suggestion_id' => $suggestion->id])
            ->test(CreateGooglePost::class)
            ->fillForm([
                'location_id' => $location->id,
                'suggested_post_text' => 'Sunday brunch every Sunday from 10:00 to 15:00.',
                'title' => 'Sunday brunch',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $post = LocationSeoSuggestion::query()
            ->where('suggestion_type', 'google_post')
            ->where('post_source_record_id', $suggestion->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($post);
        $this->assertSame($location->id, $post->location_id);
        $this->assertSame($suggestion->id, $post->post_source_record_id);
        $this->assertSame('profile_opportunity', $post->post_source);
    }

    public function test_regenerate_and_improve_still_available_after_handoff(): void
    {
        $source = file_get_contents((new \ReflectionClass(GooglePostResource::class))->getFileName());

        $this->assertStringContainsString('runTextGeneration', $source);
        $this->assertStringContainsString('Generate text with AI', $source);
        $this->assertStringContainsString('Improve', $source);
    }

    public function test_edit_page_still_boots_for_existing_google_post(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $post = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Existing post',
            'status' => 'suggested',
            'suggested_post_text' => 'Existing grounded copy.',
            'generated_at' => now(),
        ]);

        Livewire::test(EditGooglePost::class, ['record' => $post->id])->assertOk();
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
}
