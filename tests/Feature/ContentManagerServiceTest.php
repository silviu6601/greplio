<?php

namespace Tests\Feature;

use App\Models\BusinessAssessment;
use App\Models\BusinessContentItem;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ContentManager\ContentDrafter;
use App\Services\ContentManager\ContentManagerService;
use App\Services\LocationAccessService;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery\MockInterface;

class ContentManagerServiceTest extends FeatureTest
{
    /** @var array<int, int> */
    private array $cleanupTenants = [];

    protected function tearDown(): void
    {
        if ($this->cleanupTenants !== []) {
            BusinessContentItem::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            GrowthOpportunityDecision::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            GrowthOpportunity::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            BusinessGrowthPlan::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            BusinessAssessment::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            ProfileSnapshot::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            Location::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            Tenant::query()->whereIn('id', $this->cleanupTenants)->delete();
        }

        parent::tearDown();
    }

    public function test_generates_a_reviewable_business_specific_post(): void
    {
        [$location, $manager] = $this->scenario();

        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                'draft' => [
                    'headline' => 'What to know before your water heater is replaced',
                    'body' => 'We help Chicago homeowners replace an aging water heater with a straightforward process.',
                    'call_to_action' => 'Contact us',
                ],
                'model' => 'deepseek-flash',
                'prompt_version' => 1,
                'effective_prompt' => 'SYSTEM prompt',
                'input_tokens' => 100,
                'output_tokens' => 80,
                'cost_usd' => 0.001,
            ]));

        $item = app(ContentManagerService::class)->generateDraft($location, $manager);

        $this->assertSame('awaiting_approval', $item->status);
        $this->assertSame('gbp_post', $item->content_type);
        $this->assertStringContainsString('water heater', $item->body);
        $this->assertNotNull($item->content_hash);
    }

    public function test_unsupported_claim_is_withheld(): void
    {
        [$location, $manager] = $this->scenario();

        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                'draft' => [
                    'headline' => 'Best water heater repair in Chicago',
                    'body' => 'We guarantee the best water heater repair in Chicago.',
                    'call_to_action' => 'Call now',
                ],
                'model' => 'deepseek-flash',
                'prompt_version' => 1,
                'effective_prompt' => 'SYSTEM prompt',
                'input_tokens' => 100,
                'output_tokens' => 80,
                'cost_usd' => 0.001,
            ]));

        $this->expectException(InvalidArgumentException::class);

        app(ContentManagerService::class)->generateDraft($location, $manager);
    }

    public function test_rejected_topic_is_not_repeated(): void
    {
        [$location, $manager] = $this->scenario();
        $item = BusinessContentItem::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'content_type' => 'gbp_post',
            'status' => 'rejected',
            'title' => 'Why customers choose this business for Water Heater Repair',
            'dedupe_key' => hash('sha256', $location->getKey().'|gbp_post|'.Str::slug('Water Heater Repair').'|'.Str::slug('Why customers choose this business for Water Heater Repair')),
        ]);

        $this->expectException(InvalidArgumentException::class);

        app(ContentManagerService::class)->generateDraft($location, $manager);
    }

    public function test_approval_schedule_and_disabled_publication_preview(): void
    {
        [$location, $manager] = $this->scenario();
        $item = BusinessContentItem::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'content_type' => 'gbp_post',
            'status' => 'draft',
            'title' => 'Water heater post',
            'summary' => 'Useful water heater post',
            'body' => 'A useful post.',
            'draft' => ['headline' => 'Water heater post', 'body' => 'A useful post.', 'call_to_action' => 'Contact us'],
            'content_hash' => hash('sha256', json_encode(['title' => 'Water heater post', 'headline' => 'Water heater post', 'body' => 'A useful post.', 'call_to_action' => 'Contact us'])),
            'dedupe_key' => 'content-'.Str::uuid(),
        ]);
        $service = app(ContentManagerService::class);

        $service->approve($location, $manager, $item->getKey());
        $service->schedule($location, $manager, $item->getKey(), now()->addDay()->toIso8601String());
        $payload = $service->dryRunPayload($item->refresh());

        $this->assertSame('scheduled', $item->status);
        $this->assertTrue($payload['external_publishing_disabled']);
        $this->assertFalse($payload['external_publishing_supported']);
    }

    /**
     * @return array{0: Location, 1: User}
     */
    private function scenario(): array
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Test Plumbing',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);

        $assessment = BusinessAssessment::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'status' => 'completed',
        ]);
        BusinessGrowthPlan::factory()->create([
            'business_assessment_id' => $assessment->getKey(),
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'status' => 'active',
            'version' => 1,
        ]);
        ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => 'Test Plumbing',
                'primary_category' => ['name' => 'categories/gcid:plumber', 'displayName' => 'Plumber'],
                'address' => ['regionCode' => 'US', 'locality' => 'Chicago'],
                'service_items' => [],
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'expires_at' => now()->addDay(),
        ]);
        GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'opportunity_key' => 'opportunity-1',
            'snapshot_id' => 'snapshot-1',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => 'fingerprint-1',
            'type' => 'competitor_gap',
            'opportunity_category' => 'market',
            'offering' => 'Water Heater Repair',
            'title' => 'Improve water heater repair visibility',
            'summary' => 'Measured demand with a visibility gap.',
            'why_it_matters' => 'Local customers are searching for this service.',
            'evidence' => ['offering' => 'Water Heater Repair', 'service_available' => true],
            'score' => 82,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 82],
            'confidence' => 75,
            'priority' => 'high',
            'lifecycle_state' => 'confirmed',
            'detected_at' => now(),
        ]);

        return [$location, $manager];
    }
}
