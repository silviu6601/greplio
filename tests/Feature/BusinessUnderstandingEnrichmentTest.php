<?php

namespace Tests\Feature;

use App\Constants\GoogleConnectionStatus;
use App\Models\BusinessAiState;
use App\Models\BusinessAssessment;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\Tenant;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\BusinessManager\BusinessAssessmentService;
use App\Services\BusinessManager\BusinessContextService;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class BusinessUnderstandingEnrichmentTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        BusinessAssessment::query()->delete();
        BusinessGrowthPlan::query()->delete();
        BusinessFact::query()->delete();
        BusinessAiState::query()->delete();
        $this->seed(AiBrainSeeder::class);
        Queue::fake();
        config()->set('queue.default', 'redis');
    }

    public function test_connected_context_is_enriched_with_authorized_profile_facts(): void
    {
        [$tenant, $location] = $this->connectedLocation();
        $this->mockGoogleSelection($location);
        $this->mockAuthorizedProfile($location, [
            'business_name' => 'Harbor Dental',
            'description' => 'Friendly neighbourhood dental clinic.',
            'website' => 'https://example.test',
            'primary_phone' => '+1 555 0100',
            'primary_category' => ['name' => 'Dental clinic', 'displayName' => 'Dental clinic'],
            'regular_hours' => ['periods' => []],
            'service_items' => [['name' => 'Teeth cleaning']],
            'media_count' => 4,
        ]);

        $facts = app(BusinessContextService::class)->refresh($location);

        $keys = collect($facts)->pluck('key')->all();
        $this->assertContains('primary_category', $keys);
        $this->assertContains('services', $keys);
        $this->assertContains('opening_hours', $keys);
        $this->assertContains('website', $keys);
        $this->assertContains('business_description', $keys);

        $category = collect($facts)->firstWhere('key', 'primary_category');
        $this->assertSame(BusinessFact::VERIFIED_PROVIDER, $category['source_type']);
        $this->assertSame('Dental clinic', $category['value']['name']);

        // Facts are tenant-scoped to the location, never shared across tenants.
        [, $other] = $this->connectedLocation();
        $this->assertSame(0, BusinessFact::query()->whereBelongsTo($other)->count());
    }

    public function test_assessment_stores_shared_business_understanding_dimensions(): void
    {
        [$tenant, $location] = $this->connectedLocation();
        $this->mockGoogleSelection($location);
        $this->mockAuthorizedProfile($location, [
            'business_name' => 'Harbor Dental',
            'description' => 'Friendly neighbourhood dental clinic.',
            'website' => 'https://example.test',
            'primary_phone' => '+1 555 0100',
            'primary_category' => ['name' => 'Dental clinic', 'displayName' => 'Dental clinic'],
            'regular_hours' => ['periods' => []],
            'service_items' => [['name' => 'Teeth cleaning']],
            'media_count' => 4,
        ]);

        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{}',
                structured: $this->assessmentOutput(),
                inputTokens: 1000,
                outputTokens: 300,
                durationMs: 100,
                estimatedCost: 0.00066,
            )));

        $assessment = app(BusinessAssessmentService::class)->request($location, 'initial', dispatch: false);
        app(BusinessAssessmentService::class)->run($location, 'initial');

        $plan = $location->businessGrowthPlans()->where('status', 'active')->latest('version')->firstOrFail();
        $this->assertSame($assessment->id, $plan->business_assessment_id);
        $this->assertArrayHasKey('dimensions', $plan->business_understanding);
        $this->assertSame('Dental clinic', data_get($plan->business_understanding, 'dimensions.category.value'));
        $this->assertSame('observed_evidence', data_get($plan->business_understanding, 'dimensions.category.status'));
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function connectedLocation(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Harbor Dental',
            'bundle_team_id' => 'team-'.uniqid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'google-'.uniqid(),
            'google_location_name' => 'Harbor Dental',
            'google_location_address' => '1 High Street, London, UK',
            'google_connection_status' => GoogleConnectionStatus::CONNECTED->value,
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);

        return [$tenant, $location];
    }

    private function mockGoogleSelection(Location $location): void
    {
        $id = (string) $location->google_location_id;
        $this->mock(GoogleBusinessConnectionService::class, function (MockInterface $mock) use ($id): void {
            $mock->shouldReceive('locationChannelSelection')->andReturn([
                'external_id' => $id,
                'channels' => [[
                    'id' => $id,
                    'name' => 'Harbor Dental',
                    'address' => '1 High Street, London, UK',
                    'avatar_url' => 'https://example.test/business.jpg',
                ]],
                'selected_channel' => [
                    'id' => $id,
                    'name' => 'Harbor Dental',
                    'address' => '1 High Street, London, UK',
                    'avatar_url' => 'https://example.test/business.jpg',
                ],
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function mockAuthorizedProfile(Location $location, array $normalized): void
    {
        $this->mock(GoogleProfileReadService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('freshSnapshot')->once()->andReturn(new ProfileSnapshot([
                'uuid' => (string) Str::uuid(),
                'tenant_id' => $location->tenant_id,
                'location_id' => $location->getKey(),
                'provider' => 'bundle_social',
                'status' => 'completed',
                'identity_match_status' => 'verified',
                'normalized' => $normalized,
                'capability_matrix' => [],
                'provider_metadata' => [],
                'content_hash' => hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR)),
                'captured_at' => now(),
                'expires_at' => now()->addDay(),
                'cost_usd' => 0,
                'cost_basis' => 'no_charge',
            ])));
    }

    /**
     * @return array<string, mixed>
     */
    private function assessmentOutput(): array
    {
        return [
            'summary' => 'Confirm the profile description',
            'business_understanding' => 'The verified profile is a dental clinic with a description and one listed service.',
            'working_signals' => ['The verified business identity matches Google.'],
            'attention_items' => [[
                'title' => 'Description could be more specific',
                'reason' => 'The current description is brief.',
                'evidence_keys' => ['business_description', 'business_name'],
            ]],
            'opportunities' => [[
                'title' => 'Confirm the description',
                'why_it_matters' => 'A clear description helps customers choose the clinic.',
                'evidence_keys' => ['business_description'],
                'customer_involvement' => 'confirmation',
            ]],
            'prioritized_actions' => [[
                'action_key' => 'confirm_business_description',
                'purpose' => 'Confirm the description wording.',
                'priority' => 10,
                'evidence_keys' => ['business_description', 'business_name'],
            ]],
            'needs_customer_input' => true,
            'customer_request' => [
                'needed' => true,
                'type' => 'confirm_business_description',
                'reason' => 'Could you confirm the description?',
                'requested_fields' => ['business_description'],
            ],
            'no_action' => false,
        ];
    }
}
