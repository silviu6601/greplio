<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Resources\LocationContentIdeas\Pages\ListLocationContentIdeas;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages\ListLocationSeoSuggestions;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets\LocationSeoActionQueueSummary;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationUserAssignment;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\LocationSeoSuggestionQueueService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class ContentSuggestionsProfileHealthStep5Test extends FeatureTest
{
    use DatabaseTransactions;

    private LocationSeoSuggestionQueueService $queue;

    private GoogleProfileHealthService $health;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('greplio.auto_setup_sync_enabled', false);
        // Keep location access deterministic regardless of other suites that
        // toggle team-based access (config leaks across tests in one process).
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

    // ── Classification ───────────────────────────────────────

    public function test_profile_improvement_row_does_not_appear_in_content_suggestions(): void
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
        ]);

        $this->assertTrue($this->queue->contentQueue($tenant->id)->isEmpty());
        $this->assertSame([], $this->queue->contentCuratedIds($tenant->id));
    }

    public function test_post_idea_appears_in_content_suggestions(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Share a practical August dental-care update',
            'status' => 'suggested',
            'suggested_post_text' => 'August update copy.',
            'generated_at' => now(),
        ]);

        $queue = $this->queue->contentQueue($tenant->id);

        $this->assertSame(1, $queue->count());
        $this->assertStringContainsString('August dental-care', (string) $queue->first()->title);
    }

    public function test_profile_health_issue_appears_in_profile_health(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['phone'],
        ]);

        $issues = $this->health->issuesForTenant($tenant->id);

        $this->assertSame(1, $issues->count());
        $this->assertSame('missing-phone', $issues->first()['code']);
        $this->assertSame('Phone number missing', $issues->first()['title']);
    }

    public function test_post_idea_does_not_appear_in_profile_health(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Highlight Sunday brunch',
            'status' => 'suggested',
            'generated_at' => now(),
        ]);

        $this->assertTrue($this->health->issuesForTenant($tenant->id)->isEmpty());
    }

    public function test_posting_cadence_health_signal_appears_in_profile_health(): void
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

        $issues = $this->health->issuesForTenant($tenant->id);
        $cadence = $issues->firstWhere('code', 'no_google_posts');

        $this->assertNotNull($cadence);
        $this->assertSame(GoogleProfileHealthService::ACTION_CREATE_GOOGLE_POST, $cadence['action_type']);
    }

    public function test_cadence_generated_post_topic_appears_in_content_suggestions(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Publish a current update about your whitening service',
            'summary' => 'A real service topic caused by the posting-cadence signal.',
            'status' => 'suggested',
            'suggested_post_text' => 'Whitening service update copy.',
            'evidence' => [['source' => 'post_cadence', 'detail' => 'Days since latest post: 60']],
            'generated_at' => now(),
        ]);

        $queue = $this->queue->contentQueue($tenant->id);

        $this->assertSame(1, $queue->count());
        $this->assertStringContainsString('whitening service', (string) $queue->first()->title);
    }

    public function test_no_source_provenance_lost(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'review_driven_content',
            'title' => 'Turn recurring review praise into content: rooftop atmosphere',
            'status' => 'suggested',
            'suggested_post_text' => 'Atmosphere post copy.',
            'evidence' => [['source' => 'review_topics', 'detail' => 'rooftop atmosphere']],
            'generated_at' => now(),
        ]);

        $row = $this->queue->contentQueue($tenant->id)->first();

        $this->assertNotNull($row);
        $this->assertSame('rooftop atmosphere', $row->evidence[0]['detail'] ?? null);
        $this->assertStringContainsString('rooftop atmosphere', (string) $row->title);
    }

    // ── Content Suggestions page ─────────────────────────────

    public function test_content_suggestions_page_boots(): void
    {
        $this->dashboardActor();

        Livewire::test(ListLocationSeoSuggestions::class)->assertOk();
        Livewire::test(LocationSeoActionQueueSummary::class)->assertOk();
    }

    public function test_content_counts_exclude_profile_health(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Content topic one',
            'status' => 'suggested',
            'suggested_post_text' => 'Copy.',
            'generated_at' => now(),
        ]);

        for ($i = 0; $i < 5; $i++) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'profile_optimization',
                'title' => "Missing field {$i}",
                'status' => 'suggested',
                'generated_at' => now(),
            ]);
        }

        $counts = $this->queue->contentCounts($tenant->id);

        $this->assertSame(1, $counts['best']);
        $this->assertSame(1, $counts['ready_now']);
    }

    public function test_create_google_post_shown_for_post_ideas(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'title' => 'Share a service update',
            'status' => 'suggested',
            'suggested_post_text' => 'Service update copy.',
            'generated_at' => now(),
        ]);

        $html = Livewire::test(ListLocationSeoSuggestions::class)->html();

        $this->assertStringContainsString('google-posts/create?suggestion_id=', $html);
        $this->assertStringContainsString('Share a service update', $html);
    }

    public function test_review_used_where_verification_required(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'local_event_content',
            'title' => 'Local festival note',
            'status' => 'needs_verification',
            'generated_at' => now(),
        ]);

        $row = $this->queue->contentQueue($tenant->id)->first();

        $this->assertNotNull($row);
        $this->assertTrue($this->queue->requiresVerification($row));
        $this->assertSame('Review & create post', $this->queue->primaryActionLabel($row));
    }

    public function test_profile_health_only_actions_absent(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach (['profile_optimization', 'photo'] as $type) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => $type,
                'title' => 'Health row '.$type,
                'status' => 'suggested',
                'generated_at' => now(),
            ]);
        }

        $html = Livewire::test(ListLocationSeoSuggestions::class)->html();

        $this->assertStringNotContainsString('Health row profile_optimization', $html);
        $this->assertStringNotContainsString('Health row photo', $html);
        $this->assertSame(0, $this->queue->contentCounts($tenant->id)['best']);
    }

    // ── Google Profile Health page ───────────────────────────

    public function test_profile_health_page_boots(): void
    {
        $this->dashboardActor();

        Livewire::test(GoogleProfileHealth::class)->assertOk();
    }

    public function test_profile_health_grounded_issue_data_shown(): void
    {
        [$tenant, $user] = $this->dashboardActor();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Health Check Coffee']);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['phone'],
        ]);

        $html = Livewire::test(GoogleProfileHealth::class)->html();

        $this->assertStringContainsString('Health Check Coffee', $html);
        $this->assertStringContainsString('Phone number missing', $html);
    }

    public function test_missing_hours_correctly_classified(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['business_hours'],
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->first();

        $this->assertSame('Missing business hours', $issue['title']);
        $this->assertSame(GoogleProfileHealthService::ACTION_FIX_IN_GOOGLE, $issue['action_type']);
    }

    public function test_missing_phone_correctly_classified(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['phone'],
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->first();

        $this->assertSame('Phone number missing', $issue['title']);
    }

    public function test_missing_photos_correctly_classified(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'total_photos' => 10,
            'missing_profile_fields' => ['photos'],
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'missing-photos');

        $this->assertNotNull($issue);
        $this->assertSame('Add current photos', $issue['title']);
        $this->assertSame(GoogleProfileHealthService::ACTION_ADD_PHOTOS, $issue['action_type']);
    }

    public function test_stale_or_no_recent_post_correctly_classified(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 3,
            'days_since_latest_post' => 60,
            'latest_post_at' => now()->subDays(60),
            'synced_at' => now(),
        ]);

        $issue = $this->health->issuesForTenant($tenant->id)->firstWhere('code', 'no_recent_google_post');

        $this->assertNotNull($issue);
        $this->assertStringContainsString('60', (string) $issue['title']);
        $this->assertSame(GoogleProfileHealthService::ACTION_CREATE_GOOGLE_POST, $issue['action_type']);
    }

    public function test_no_invented_health_issues(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        // No snapshot at all -> no issues.
        $this->assertTrue($this->health->issuesForTenant($tenant->id)->isEmpty());

        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'posts_count' => 5,
            'days_since_latest_post' => 3,
            'latest_post_at' => now()->subDays(3),
            'synced_at' => now(),
            'total_photos' => 20,
            'main_image_present' => true,
            'logo_present' => true,
            'profile_completeness_score' => 95,
            'missing_profile_fields' => [],
        ]);

        $this->assertTrue($this->health->issuesForTenant($tenant->id)->isEmpty());
    }

    public function test_correct_recommended_action_per_issue(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'missing_profile_fields' => ['website'],
            'total_photos' => 1,
            'posts_count' => 0,
            'profile_completeness_score' => 40,
        ]);

        $issues = $this->health->issuesForTenant($tenant->id);

        $this->assertSame(GoogleProfileHealthService::ACTION_FIX_IN_GOOGLE, $issues->firstWhere('code', 'missing-website')['action_type']);
        $this->assertSame(GoogleProfileHealthService::ACTION_ADD_PHOTOS, $issues->firstWhere('code', 'photos_low')['action_type']);
        $this->assertSame(GoogleProfileHealthService::ACTION_CREATE_GOOGLE_POST, $issues->firstWhere('code', 'no_google_posts')['action_type']);
        // Generic completeness row is suppressed when specific issues exist.
        $this->assertNull($issues->firstWhere('code', 'profile_completeness'));
    }

    // ── Tenant / permissions ─────────────────────────────────

    public function test_tenant_isolation(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $locationA = Location::factory()->create(['tenant_id' => $tenantA->id]);
        $locationB = Location::factory()->create(['tenant_id' => $tenantB->id]);

        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $locationA->id,
            'missing_profile_fields' => ['phone'],
        ]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenantB->id,
            'location_id' => $locationB->id,
            'missing_profile_fields' => ['phone'],
        ]);

        $issues = $this->health->issuesForTenant($tenantA->id);

        $this->assertSame(1, $issues->count());
        $this->assertSame($locationA->id, $issues->first()['location_id']);
    }

    public function test_location_permissions_scope_health_issues(): void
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
            LocationSeoSnapshot::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'missing_profile_fields' => ['phone'],
            ]);
        }

        $issues = $this->health->issuesForTenant($tenant->id, $user, $tenant);

        dump([
            'teams_enabled' => config('app.teams_enabled'),
            'accessible' => app(LocationAccessService::class)->accessibleLocationIds($user, $tenant)->all(),
        ]);

        $this->assertSame(1, $issues->count());
        $this->assertSame($visible->id, $issues->first()['location_id']);
    }

    // ── Regression ───────────────────────────────────────────

    public function test_ideas_and_sources_page_unchanged(): void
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

    public function test_suggestions_step4_deduplication_still_works(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        foreach (['Cadence topic A', 'Cadence topic B'] as $title) {
            LocationSeoSuggestion::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'suggestion_type' => 'google_post',
                'title' => $title,
                'summary' => 'Establish a consistent Google Business Profile posting cadence.',
                'status' => 'suggested',
                'generated_at' => now(),
            ]);
        }

        // Cadence meta instructions never surface as content ideas.
        $this->assertTrue($this->queue->contentQueue($tenant->id)->isEmpty());

        // Legacy all-types queue still collapses both cadence rows to one.
        $this->assertSame(1, $this->queue->customerQueue($tenant->id)->count());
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
