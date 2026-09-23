<?php

namespace Tests\Feature;

use App\Constants\CustomerIssueStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Filament\Dashboard\Widgets\GreplioHomeBriefWidget;
use App\Filament\Dashboard\Widgets\GreplioHomeLocalSeoWidget;
use App\Models\BusinessProfileSnapshot;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\LocalSeoCompetitorSnapshot;
use App\Models\LocalVisibilityIntelligence;
use App\Models\Location;
use App\Models\Review;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\BusinessProfileProviders\DataForSeoBusinessProfileProvider;
use App\Services\Greplio\Dashboard\DashboardOrchestrationService;
use App\Services\LocalSeo\LocalSeoCompetitorEnrichmentService;
use App\Services\LocalSeo\LocalSeoCompetitorResolver;
use App\Services\LocalSeo\LocalSeoHealthService;
use App\Services\LocalSeo\LocalSeoIdentityTrustService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 36B — Local SEO health engine: provider parsing, identity trust,
 * canonical competitors, deterministic dimensions and ownership routing.
 */
class LocalSeoStep36bTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_provider_parses_the_my_business_info_contract(): void
    {
        $provider = app(DataForSeoBusinessProfileProvider::class);

        $facts = $provider->seoFacts($this->providerItem(), ['Restaurant'], 0.003);

        $this->assertSame('1234567890123456789', $facts['identity']['cid']);
        $this->assertSame('ChIJplace', $facts['identity']['place_id']);
        $this->assertSame('+40700000000', $facts['contact']['phone']);
        $this->assertSame('https://example.test/', $facts['contact']['website']);
        $this->assertSame('https://example.test/book', $facts['contact']['booking_url']);
        $this->assertSame('Restaurant', $facts['profile']['primary_category']);
        $this->assertTrue($facts['profile']['is_claimed']);
        $this->assertSame('Open', $facts['hours']['current_status']);
        $this->assertTrue($facts['visual']['logo_present']);
        $this->assertSame(42, $facts['visual']['total_photos']);
        $this->assertContains('Outdoor seating', $facts['capabilities']['available_attributes']);
        $this->assertContains('Dinner', $facts['capabilities']['services']);
        $this->assertSame(4.6, $facts['reputation']['rating']);
        $this->assertSame(321, $facts['reputation']['review_count']);
        $this->assertContains('rooftop', $facts['customer_language']['place_topics']);
        $this->assertSame(0.003, $facts['observation']['provider_cost_usd']);
        $this->assertSame('dataforseo', $facts['observation']['provider']);
    }

    public function test_provider_tolerates_missing_and_category_specific_fields(): void
    {
        $provider = app(DataForSeoBusinessProfileProvider::class);

        $facts = $provider->seoFacts(['title' => 'Minimal Business']);

        $this->assertNull($facts['identity']['cid']);
        $this->assertNull($facts['contact']['phone']);
        $this->assertSame([], $facts['capabilities']['services']);
        $this->assertSame([], $facts['customer_language']['place_topics']);
        $this->assertNull($facts['reputation']['rating']);
        $this->assertNull($facts['visual']['total_photos']);
    }

    public function test_identity_trust_blocks_conflicting_geography(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $location->update(['latitude' => 44.4268, 'longitude' => 26.1025]);

        $trust = app(LocalSeoIdentityTrustService::class);

        $this->assertSame(
            LocalSeoIdentityTrustService::TRUSTED,
            $trust->forOwnerProfile($location, ['identity' => ['place_id' => 'ChIJx'], 'geography' => ['latitude' => 44.4268, 'longitude' => 26.1025]])['state'],
        );

        $this->assertSame(
            LocalSeoIdentityTrustService::CONFLICT,
            $trust->forOwnerProfile($location, ['identity' => ['place_id' => 'ChIJx'], 'geography' => ['latitude' => 40.7, 'longitude' => -74.0]])['state'],
        );

        $this->assertSame(
            LocalSeoIdentityTrustService::INSUFFICIENT,
            $trust->forOwnerProfile($location, ['identity' => [], 'geography' => []])['state'],
        );
    }

    public function test_recurring_competitors_come_from_local_visibility_only(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->competitorEvidence($tenant, $location);

        $competitors = app(LocalSeoCompetitorResolver::class)->recurringFor($location);

        $this->assertCount(3, $competitors);
        $this->assertSame('Recurring Bar', $competitors[0]['name']);
        $this->assertSame(4, $competitors[0]['recurrence']);

        /* people_also_search style related businesses never become competitors. */
        $this->assertNotContains('Related Business', array_column($competitors, 'name'));
    }

    public function test_competitor_enrichment_reuses_fresh_snapshots_and_keeps_last_good(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->competitorEvidence($tenant, $location);

        foreach ([
            ['recurring-bar', 'Recurring Bar', 4, 4.5, 900, 500],
            ['second-bar', 'Second Bar', 3, 4.2, 600, 400],
            ['third-bar', 'Third Bar', 2, 4.8, 1200, 700],
        ] as [$key, $name, $recurrence, $rating, $reviews, $photos]) {
            LocalSeoCompetitorSnapshot::query()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'competitor_key' => $key,
                'name' => $name,
                'recurrence' => $recurrence,
                'identity_trust' => LocalSeoIdentityTrustService::TRUSTED,
                'provider_status' => 'ok',
                'rating' => $rating,
                'review_count' => $reviews,
                'total_photos' => $photos,
                'observed_at' => now()->subDay(),
                'expires_at' => now()->addDays(3),
            ]);
        }

        $service = app(LocalSeoCompetitorEnrichmentService::class);
        $metrics = $service->enrichLocation($location, 3);

        $this->assertSame(3, $metrics['reuses'], 'fresh snapshots must not trigger provider calls');
        $this->assertSame(0, $metrics['calls']);
        Http::assertNothingSent();

        /* A failed refresh keeps the last-good snapshot values. */
        Http::fake(['*' => Http::response(['status_code' => 40503, 'tasks' => [['status_code' => 40503, 'status_message' => 'POST Data Is Invalid.']]], 200)]);

        $service->enrichLocation($location, 3, force: true);

        $snapshot = LocalSeoCompetitorSnapshot::query()
            ->where('location_id', $location->id)
            ->where('competitor_key', 'recurring-bar')
            ->first();

        $this->assertSame(900, $snapshot->review_count, 'last-good metrics survive a provider failure');
    }

    public function test_health_dimensions_are_deterministic_and_never_numeric_scores(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->ownerSnapshot($tenant, $location, [
            'phone' => null,
            'website' => null,
            'total_photos' => 3,
            'logo_present' => true,
            'main_image_present' => true,
        ]);
        $this->competitorEvidence($tenant, $location);
        $this->competitorSnapshots($tenant, $location);

        $health = app(LocalSeoHealthService::class)->forLocation($location);

        $this->assertSame(LocalSeoHealthService::NEEDS_ATTENTION, $health['dimensions']['profile_basics']['state']);
        $this->assertSame(LocalSeoHealthService::OPPORTUNITY, $health['dimensions']['visual_presence']['state']);
        $this->assertSame(LocalSeoHealthService::NEEDS_ATTENTION, $health['overall_state']);
        $this->assertSame('Google Profile Health', $health['canonical_owner']);
        $this->assertArrayNotHasKey('score', $health);
        $this->assertArrayNotHasKey('percentage', $health);
        $this->assertStringNotContainsString('/100', json_encode($health));
    }

    public function test_health_reports_insufficient_data_instead_of_guessing(): void
    {
        [$tenant, $user, $location] = $this->fixture();

        $health = app(LocalSeoHealthService::class)->forLocation($location);

        $this->assertSame(LocalSeoHealthService::INSUFFICIENT_DATA, $health['dimensions']['reputation']['state']);
        $this->assertSame(LocalSeoHealthService::INSUFFICIENT_DATA, $health['dimensions']['local_visibility']['state']);
        $this->assertContains($health['overall_state'], [LocalSeoHealthService::INSUFFICIENT_DATA, LocalSeoHealthService::NEEDS_ATTENTION]);
    }

    public function test_review_growth_and_visibility_own_their_opportunities(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->ownerSnapshot($tenant, $location, [
            'rating' => 4.1,
            'review_count' => 50,
            'total_photos' => 900,
        ]);
        $this->competitorEvidence($tenant, $location);
        $this->competitorSnapshots($tenant, $location);

        $health = app(LocalSeoHealthService::class)->forLocation($location);

        $this->assertSame(LocalSeoHealthService::OPPORTUNITY, $health['dimensions']['reputation']['state']);
        $this->assertSame('Review Growth', $health['dimensions']['reputation']['owner']);
        $this->assertSame(LocalSeoHealthService::OPPORTUNITY, $health['overall_state']);
        $this->assertSame('Review Growth', $health['canonical_owner']);
    }

    public function test_competitor_facts_never_become_owner_recommendations(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->ownerSnapshot($tenant, $location, [
            'services' => [],
            'attributes' => [],
            'primary_category' => 'Bar',
            'description' => 'A long enough verified description for this business profile.',
            'additional_categories' => ['Lounge'],
        ]);
        $this->competitorEvidence($tenant, $location);

        LocalSeoCompetitorSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'competitor_key' => 'outdoor-seating-bar',
            'name' => 'Outdoor Seating Bar',
            'recurrence' => 5,
            'identity_trust' => LocalSeoIdentityTrustService::TRUSTED,
            'provider_status' => 'ok',
            'services' => ['Rooftop dining'],
            'attributes' => ['Outdoor seating'],
            'rating' => 4.7,
            'review_count' => 1500,
            'total_photos' => 800,
            'observed_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        $health = app(LocalSeoHealthService::class)->forLocation($location);
        $payload = json_encode($health);

        /* Competitor services/attributes are comparison evidence only. */
        $this->assertStringNotContainsString('Outdoor seating', $payload);
        $this->assertStringNotContainsString('Rooftop dining', $payload);
    }

    public function test_dashboard_uses_the_health_contract_and_groups_work(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->ownerSnapshot($tenant, $location, ['phone' => null, 'website' => null]);
        $this->competitorEvidence($tenant, $location);
        $this->competitorSnapshots($tenant, $location);
        $this->customerIssue($tenant, $location, CustomerIssueStatus::NEEDS_ATTENTION);
        $this->act($tenant, $user);

        $rows = app(LocalSeoHealthService::class)->portfolio($tenant);
        $this->assertSame($location->name, $rows[0]['location_name']);
        $this->assertSame(LocalSeoHealthService::NEEDS_ATTENTION, $rows[0]['overall_state']);

        Livewire::test(GreplioHomeBriefWidget::class)
            ->assertOk()
            ->assertSee('Needs your attention')
            ->assertSee('Ready for you');

        Livewire::test(GreplioHomeLocalSeoWidget::class)
            ->assertOk()
            ->assertSee('Local SEO health')
            ->assertSee($location->name);

        $brief = app(DashboardOrchestrationService::class)->brief($tenant, $user);
        $this->assertSame(0, count($brief['duplicates']));
        $this->assertLessThanOrEqual(3, count($brief['watching']));
    }

    public function test_dashboard_render_makes_no_ai_or_provider_call_and_mutates_nothing(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        $this->ownerSnapshot($tenant, $location, ['phone' => null]);
        $this->competitorEvidence($tenant, $location);
        $this->act($tenant, $user);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $before = [
            'snapshots' => BusinessProfileSnapshot::query()->count(),
            'competitors' => LocalSeoCompetitorSnapshot::query()->count(),
            'issues' => CustomerIssue::query()->count(),
        ];

        Livewire::test(Dashboard::class)->assertOk();
        Livewire::test(GoogleProfileHealth::class)->assertOk();

        Http::assertNothingSent();

        $this->assertSame($before['snapshots'], BusinessProfileSnapshot::query()->count());
        $this->assertSame($before['competitors'], LocalSeoCompetitorSnapshot::query()->count());
        $this->assertSame($before['issues'], CustomerIssue::query()->count());
    }

    public function test_competitor_snapshots_are_tenant_isolated(): void
    {
        [$tenant, $user, $location] = $this->fixture();
        [$otherTenant, $otherUser, $otherLocation] = $this->fixture();

        $this->ownerSnapshot($tenant, $location);
        $this->ownerSnapshot($otherTenant, $otherLocation, ['rating' => 4.9, 'review_count' => 10]);
        $this->competitorEvidence($otherTenant, $otherLocation);

        LocalSeoCompetitorSnapshot::query()->create([
            'tenant_id' => $otherTenant->id,
            'location_id' => $otherLocation->id,
            'competitor_key' => 'foreign-bar',
            'name' => 'Foreign Bar',
            'recurrence' => 5,
            'identity_trust' => LocalSeoIdentityTrustService::TRUSTED,
            'provider_status' => 'ok',
            'rating' => 4.9,
            'review_count' => 5000,
            'total_photos' => 4000,
            'observed_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        $health = app(LocalSeoHealthService::class)->forLocation($location);

        $this->assertStringNotContainsString('Foreign Bar', (string) json_encode($health));
        $this->assertSame(0, $health['dimensions']['visual_presence']['evidence']['competitor_median_photos'] ?? 0);
    }

    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function fixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Rooftop Bars',
            'city' => 'New York',
            'state' => 'NY',
            'latitude' => 40.7442,
            'longitude' => -73.9886,
        ]);

        return [$tenant, $user, $location];
    }

    /**
     * @return array<string, mixed>
     */
    private function providerItem(): array
    {
        return [
            'title' => 'Example Rooftop',
            'cid' => '1234567890123456789',
            'place_id' => 'ChIJplace',
            'phone' => '+40700000000',
            'url' => 'https://example.test/',
            'book_online_url' => 'https://example.test/book',
            'description' => 'A rooftop bar with a verified long description for tests.',
            'is_claimed' => true,
            'total_photos' => 42,
            'logo' => 'https://example.test/logo.png',
            'main_image' => 'https://example.test/main.png',
            'work_time' => ['work_hours' => ['timetable' => []], 'current_status' => 'Open'],
            'attributes' => [
                'available_attributes' => ['Outdoor seating' => true, 'Wheelchair accessible' => true],
                'unavailable_attributes' => ['Dogs allowed'],
            ],
            'services' => [['name' => 'Dinner'], 'Late night'],
            'rating' => ['value' => 4.6, 'votes_count' => 321, 'distribution' => ['5' => 200]],
            'rating_distribution' => ['5' => 200, '4' => 80],
            'place_topics' => [['title' => 'rooftop'], ['title' => 'cocktails']],
            'latitude' => 40.7442,
            'longitude' => -73.9886,
            'address' => '1 Broadway, New York, NY',
            'people_also_search' => [['title' => 'Related Business', 'cid' => '999']],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function ownerSnapshot(Tenant $tenant, Location $location, array $overrides = []): BusinessProfileSnapshot
    {
        /* array_key_exists keeps an intentional null (missing on Google) null. */
        $phone = array_key_exists('phone', $overrides) ? $overrides['phone'] : '+40700000000';
        $website = array_key_exists('website', $overrides) ? $overrides['website'] : 'https://example.test/';

        $facts = [
            'identity' => ['cid' => '1234567890123456789', 'place_id' => 'ChIJplace'],
            'contact' => ['phone' => $phone, 'website' => $website],
            'profile' => [
                'description' => $overrides['description'] ?? 'A long enough verified description for this business profile.',
                'primary_category' => $overrides['primary_category'] ?? 'Bar',
                'additional_categories' => $overrides['additional_categories'] ?? ['Lounge'],
                'is_claimed' => true,
            ],
            'hours' => ['work_hours' => ['timetable' => []], 'current_status' => 'Open'],
            'visual' => [
                'logo_present' => $overrides['logo_present'] ?? true,
                'main_image_present' => $overrides['main_image_present'] ?? true,
                'total_photos' => $overrides['total_photos'] ?? 900,
            ],
            'capabilities' => ['services' => $overrides['services'] ?? ['Dinner'], 'available_attributes' => $overrides['attributes'] ?? ['Outdoor seating']],
            'reputation' => ['rating' => $overrides['rating'] ?? 4.4, 'review_count' => $overrides['review_count'] ?? 300, 'rating_distribution' => []],
            'customer_language' => ['place_topics' => ['rooftop']],
            'geography' => ['latitude' => 40.7442, 'longitude' => -73.9886, 'address' => '1 Broadway, New York, NY'],
            'observation' => ['observed_at' => now()->toIso8601String(), 'provider' => 'dataforseo', 'provider_cost_usd' => 0.003],
        ];

        return BusinessProfileSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'business_name' => 'Rooftop Bars',
            'rating' => $overrides['rating'] ?? 4.4,
            'review_count' => $overrides['review_count'] ?? 300,
            'primary_category' => $overrides['primary_category'] ?? 'Bar',
            'additional_categories' => $overrides['additional_categories'] ?? ['Lounge'],
            'phone' => $phone,
            'website' => $website,
            'description' => $overrides['description'] ?? 'A long enough verified description for this business profile.',
            'work_hours' => ['timetable' => []],
            'is_claimed' => true,
            'total_photos' => $overrides['total_photos'] ?? 900,
            'seo_facts' => $facts,
            'synced_at' => now(),
        ]);
    }

    private function competitorEvidence(Tenant $tenant, Location $location): LocalVisibilityIntelligence
    {
        return LocalVisibilityIntelligence::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'prompt_version' => 'local-visibility:v1',
            'context_fingerprint' => hash('sha256', 'lv-'.$location->id),
            'status' => 'ok',
            'payload' => [
                'competitors_to_watch' => [
                    ['name' => 'Recurring Bar', 'rating' => 4.5, 'review_count' => 900, 'recurrence' => 4, 'best_observed_position' => 1],
                    ['name' => 'Second Bar', 'rating' => 4.2, 'review_count' => 600, 'recurrence' => 3, 'best_observed_position' => 2],
                    ['name' => 'Third Bar', 'rating' => 4.8, 'review_count' => 1200, 'recurrence' => 2, 'best_observed_position' => 4],
                    ['name' => 'Related Business', 'rating' => 4.0, 'review_count' => 10, 'recurrence' => 1, 'best_observed_position' => 9],
                ],
            ],
            'generated_at' => now(),
        ]);
    }

    private function competitorSnapshots(Tenant $tenant, Location $location): void
    {
        foreach ([
            ['recurring-bar', 'Recurring Bar', 4, 4.5, 900, 500],
            ['second-bar', 'Second Bar', 3, 4.2, 600, 400],
            ['third-bar', 'Third Bar', 2, 4.8, 1200, 700],
        ] as [$key, $name, $recurrence, $rating, $reviews, $photos]) {
            LocalSeoCompetitorSnapshot::query()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'competitor_key' => $key,
                'name' => $name,
                'recurrence' => $recurrence,
                'identity_trust' => LocalSeoIdentityTrustService::TRUSTED,
                'provider_status' => 'ok',
                'rating' => $rating,
                'review_count' => $reviews,
                'total_photos' => $photos,
                'observed_at' => now()->subDay(),
                'expires_at' => now()->addDays(3),
            ]);
        }
    }

    private function customerIssue(Tenant $tenant, Location $location, string $status): CustomerIssue
    {
        $review = Review::factory()->create(['tenant_id' => $tenant->id, 'location_id' => $location->id]);
        $analysis = CustomerIssueAnalysis::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'primary_issue' => 'Slow service',
            'what_happened' => 'Guests reported long waits.',
            'contract_valid' => true,
            'analyzed_at' => now(),
        ]);

        return CustomerIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_id' => $review->id,
            'analysis_id' => $analysis->id,
            'status' => $status,
        ]);
    }

    private function act(Tenant $tenant, User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
