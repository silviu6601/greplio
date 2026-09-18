<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileManager;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ProfileManager\GoogleProfileFactsBuilder;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerIntelligenceEngine;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerProductionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 28B — Google Profile Health production + KISS UX.
 *
 * No external provider calls: HTTP is faked and the AI router is mocked.
 */
class GoogleProfileHealthProductionStep28BTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.google_profile_manager_canonical_enabled', true);
    }

    public function test_page_shows_one_row_per_location_with_the_calibrated_plan(): void
    {
        [$tenant, $user] = $this->actor();
        $first = $this->location($tenant, 'La Umbreluțe');
        $second = $this->location($tenant, 'Rooftop Bars NYC');

        $this->plan($tenant, $first, [
            'profile_state' => GoogleProfileManager::STATE_FIX_FIRST,
            'top_action' => $this->action('unclaimed_profile', 'Check owner access to this profile'),
        ]);
        $this->plan($tenant, $second, [
            'profile_state' => GoogleProfileManager::STATE_IMPROVE,
            'top_action' => $this->action('missing_phone', 'Add a phone number'),
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('La Umbreluțe')
            ->assertSee('Rooftop Bars NYC')
            ->assertSee('Fix first')
            ->assertSee('Improve')
            ->assertSee('Check owner access to this profile')
            ->assertSee('Add a phone number')
            ->assertDontSee('Health issue')
            ->assertDontSee('Missing business hours')
            ->assertDontSee('google-profile-manager:v2')
            ->assertDontSee('GREPLIO_CAN_DO')
            ->assertDontSee('deepseek');
    }

    public function test_drawer_shows_the_plan_and_the_other_workflow_handoffs(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_services', 'List the dental services you offer', GoogleProfileManager::CAPABILITY_NEEDS_CUSTOMER_INFO),
            'other_actions' => [
                $this->action('missing_description', 'Improve your business description'),
                $this->action('weak_photos', 'Add more current photos'),
            ],
            'what_is_good' => ['Opening hours are complete.', 'The website is set.'],
            'context_signals' => [[
                'code' => 'reviews_awaiting_reply',
                'workflow' => 'reviews',
                'count' => 5,
                'message' => '5 reviews still need replies.',
                'link_intent' => 'open_reviews',
            ]],
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->mountTableAction('reviewProfile', $location)
            ->assertMountedActionModalSee([
                'Profile summary',
                'Fix first',
                'List the dental services you offer',
                'Next improvements',
                'Improve your business description',
                'Add more current photos',
                'What looks good',
                'Opening hours are complete.',
                'Other Greplio work',
                '5 reviews still need replies.',
                'Open Reviews',
                'Open Google Posts',
            ])
            ->assertMountedActionModalDontSee([
                'GREPLIO_CAN_DO',
                'issue_code',
                'google-profile-manager:v2',
            ]);
    }

    public function test_data_warning_appears_only_for_an_internal_conflict(): void
    {
        [$tenant, $user] = $this->actor();
        $withConflict = $this->location($tenant, 'RoofTop at Exchange Place');
        $without = $this->location($tenant, 'Berăria Veche');

        $this->plan($tenant, $withConflict, [
            'warnings' => [[
                'code' => 'stored_vs_verified_address',
                'message' => 'Internal record differs.',
                'tone' => 'context',
                'class' => 'greplio_record_needs_review',
                'customer_action_safe' => false,
            ]],
        ]);
        $this->plan($tenant, $without);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->mountTableAction('reviewProfile', $withConflict)
            ->assertMountedActionModalSee(['We found conflicting address information in Greplio'])
            ->assertMountedActionModalDontSee(['Fix your Google address']);

        Livewire::test(GoogleProfileHealth::class)
            ->mountTableAction('reviewProfile', $without)
            ->assertMountedActionModalDontSee(['conflicting address information']);
    }

    public function test_capability_actions_are_truthful(): void
    {
        [$tenant, $user] = $this->actor();
        $post = $this->location($tenant, 'Post Location');
        $external = $this->location($tenant, 'Google Location', ['google_maps_url' => 'https://maps.google.com/?cid=999']);

        $this->plan($tenant, $post, [
            'top_action' => $this->action('stale_google_posts', 'Publish a current update', GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO),
        ]);
        $this->plan($tenant, $external, [
            'top_action' => $this->action('missing_hours', 'Add your opening hours', GoogleProfileManager::CAPABILITY_OPEN_GOOGLE),
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->assertSee('Create Google Post')
            ->assertSee('Open Google');

        $plans = app(GoogleProfileManagerProductionService::class);

        $this->assertSame('Create Google Post', $plans->planForLocation($post)['fix_first']['button_label']);
        $this->assertStringContainsString('/google-posts/create', (string) $plans->planForLocation($post)['fix_first']['url']);
        $this->assertSame('https://maps.google.com/?cid=999', $plans->planForLocation($external)['fix_first']['url']);
    }

    public function test_rollback_switch_renders_the_legacy_checklist(): void
    {
        config()->set('services.greplio.google_profile_manager_canonical_enabled', false);

        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Legacy Location');
        $this->profileSnapshot($location, ['phone' => null]);
        LocationSeoSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source' => 'dataforseo',
            'missing_profile_fields' => ['phone'],
            'profile_completeness_score' => 80,
            'synced_at' => now(),
        ]);
        $this->plan($tenant, $location);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('Health issue')
            ->assertSee('Recommended action');
    }

    public function test_analysis_is_queued_asynchronously_only(): void
    {
        $service = app(GoogleProfileManagerProductionService::class);

        config()->set('services.greplio.google_profile_manager_canonical_enabled', true);
        config()->set('queue.default', 'sync');
        $this->assertFalse($service->shouldQueueAnalysis());

        config()->set('queue.default', 'redis');
        $this->assertTrue($service->shouldQueueAnalysis());

        config()->set('services.greplio.google_profile_manager_canonical_enabled', false);
        $this->assertFalse($service->shouldQueueAnalysis());
    }

    public function test_tenant_isolation_and_no_provider_calls_on_render(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Visible Location');
        $this->plan($tenant, $location);

        [$otherTenant] = $this->actor();
        $hidden = $this->location($otherTenant, 'Hidden Location');
        $this->plan($otherTenant, $hidden);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('Visible Location')
            ->assertDontSee('Hidden Location')
            ->mountTableAction('reviewProfile', $location)
            ->assertOk();

        $this->assertSame(0, Http::recorded()->count());
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        return [$tenant, $user];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function location(Tenant $tenant, string $name, array $attributes = []): Location
    {
        return Location::factory()->create($attributes + [
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Iași',
            'state' => 'IS',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function plan(Tenant $tenant, Location $location, array $overrides = []): GoogleProfileManagerAnalysis
    {
        $this->profileSnapshot($location);

        $context = app(GoogleProfileFactsBuilder::class)->build(
            $location,
            null,
            GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
        );

        return GoogleProfileManagerAnalysis::query()->create($overrides + [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'prompt_version' => GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
            'playbook_version' => 'google-profile-playbook:test',
            'playbook_hash' => 'hash',
            'context_fingerprint' => $context['fingerprint'],
            'provider' => 'deepseek',
            'model' => 'deepseek-v4-pro',
            'profile_state' => GoogleProfileManager::STATE_IMPROVE,
            'top_action' => $this->action('missing_phone', 'Add a phone number'),
            'other_actions' => [],
            'deferred_actions' => [],
            'context_signals' => [],
            'what_is_good' => [],
            'warnings' => [],
            'facts' => $context['facts'],
            'capability_audit' => ['corrected' => 0, 'deferred_actions' => 0, 'customer_actions' => 1],
            'contract_valid' => true,
            'capability_corrected' => false,
            'analyzed_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function action(string $issueCode, string $title, string $capability = GoogleProfileManager::CAPABILITY_OPEN_GOOGLE): array
    {
        return [
            'issue_code' => $issueCode,
            'title' => $title,
            'why_it_matters' => 'Customers cannot see this information, so they cannot act on it.',
            'recommended_action' => 'Update this detail in Google.',
            'action_type' => 'customer_edit_in_google',
            'priority' => 'FIX_FIRST',
            'fact_basis' => ['verified_profile'],
            'customer_impact' => 'Customers get accurate information.',
            'local_visibility_relevance' => null,
            'action_capability' => $capability,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function profileSnapshot(Location $location, array $attributes = []): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create($attributes + [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'business_name' => (string) $location->name,
            'primary_category' => 'bar',
            'phone' => '+15550001111',
            'website' => 'https://example.test/',
            'address' => '1 Elm Street, Springfield, IL 62704',
            'work_hours' => ['timetable' => ['monday' => [['open' => ['hour' => 9]]]]],
            'total_photos' => 12,
            'is_claimed' => true,
            'description' => 'A neighbourhood place.',
            'raw_payload' => ['logo' => true],
            'synced_at' => now()->subHour(),
        ]);
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
