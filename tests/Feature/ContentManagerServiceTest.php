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
use App\Services\ContentManager\ContentTopicSelector;
use App\Services\LocationAccessService;
use App\Services\Prospects\GrowthOpportunityEngine;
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

    public function test_a_post_that_rewords_a_declined_service_cannot_be_approved_or_edited_in(): void
    {
        [$location, $manager] = $this->scenario();
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                'draft' => ['headline' => 'Water heaters', 'body' => 'We repair water heaters.', 'call_to_action' => 'Contact us'],
                'model' => 'deepseek-flash', 'prompt_version' => 1, 'effective_prompt' => 'SYSTEM prompt', 'input_tokens' => 1, 'output_tokens' => 1, 'cost_usd' => 0.001,
            ]));
        $service = app(ContentManagerService::class);
        $item = $service->generateDraft($location, $manager);
        GrowthOpportunityDecision::query()->updateOrCreate([
            'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(), 'scope_key' => 'location:'.$location->getKey(), 'business_key' => 'location:'.$location->getKey(),
            'subject_type' => 'service', 'subject_key' => 'Water heater repair',
        ], [
            'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(), 'scope_key' => 'location:'.$location->getKey(), 'business_key' => 'location:'.$location->getKey(),
            'subject_type' => 'service', 'subject_key' => 'Water heater repair', 'decision' => GrowthOpportunityDecision::NO, 'decided_at' => now(),
        ]);

        foreach ([fn () => $service->approve($location, $manager, $item->id),
            fn () => $service->updateDraft($location, $manager, $item->id, ['headline' => 'Spring', 'body' => 'Ask how we repair your water heater.', 'call_to_action' => 'Call'])] as $action) {
            try {
                $action();
                $this->fail('A declined service was accepted.');
            } catch (InvalidArgumentException) {
                $this->assertSame('awaiting_approval', $item->refresh()->status);
            }
        }
    }

    public function test_repeated_generation_returns_existing_draft_without_a_second_paid_call(): void
    {
        [$location, $manager] = $this->scenario();

        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                'draft' => [
                    'headline' => 'Water heater repair in Chicago',
                    'body' => 'We repair water heaters.',
                    'call_to_action' => 'Contact us',
                ],
                'model' => 'deepseek-flash',
                'prompt_version' => 1,
                'effective_prompt' => 'SYSTEM prompt',
                'input_tokens' => 100,
                'output_tokens' => 80,
                'cost_usd' => 0.001,
            ]));

        $service = app(ContentManagerService::class);
        $first = $service->generateDraft($location, $manager);
        $second = $service->generateDraft($location, $manager);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, BusinessContentItem::query()
            ->where('location_id', $location->getKey())
            ->where('content_type', 'gbp_post')
            ->count());
    }

    public function test_saved_draft_marks_its_topic_as_prepared(): void
    {
        [$location, $manager] = $this->scenario();

        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                'draft' => [
                    'headline' => 'Water heater repair in Chicago',
                    'body' => 'We repair water heaters.',
                    'call_to_action' => 'Contact us',
                ],
                'model' => 'deepseek-flash',
                'prompt_version' => 1,
                'effective_prompt' => 'SYSTEM prompt',
                'input_tokens' => 100,
                'output_tokens' => 80,
                'cost_usd' => 0.001,
            ]));

        app(ContentManagerService::class)->generateDraft($location, $manager);

        $topic = app(ContentManagerService::class)
            ->topics($location)
            ->firstWhere('related_service', 'Water Heater Repair');

        $this->assertNotNull($topic);
        $this->assertTrue($topic['has_draft']);
        $this->assertNotNull($topic['existing_item_id']);
    }

    public function test_a_superseded_correction_can_be_replaced_without_a_duplicate_active_draft(): void
    {
        [$location] = $this->scenario();
        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->twice()->andReturn([
                'draft' => [
                    'headline' => 'A useful water heater guide',
                    'body' => 'Learn what to consider before asking about water heater repair.',
                    'call_to_action' => 'Contact the business.',
                ],
                'model' => 'deepseek-flash',
                'prompt_version' => 1,
                'effective_prompt' => 'SYSTEM prompt',
                'input_tokens' => 100,
                'output_tokens' => 80,
                'cost_usd' => 0.001,
            ]));
        $topic = app(ContentTopicSelector::class)->select($location);
        $service = app(ContentManagerService::class);
        $first = $service->generateAutomaticDraft($location, [
            ...$topic,
            'generation_period' => '2026-W52',
            'generation_attempt' => 1,
        ]);
        $first->forceFill(['status' => 'superseded'])->save();

        $second = $service->generateAutomaticDraft($location, [
            ...$topic,
            'generation_period' => '2026-W52',
            'generation_attempt' => 2,
        ]);

        $this->assertNotSame($first->getKey(), $second->getKey());
        $this->assertSame(1, BusinessContentItem::query()
            ->where('location_id', $location->getKey())
            ->where('content_type', 'gbp_post')
            ->where('status', 'awaiting_approval')
            ->count());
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

    public function test_detected_measurement_needed_opportunity_flows_into_content_topics(): void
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
        ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => 'Test Plumbing',
                'primary_phone' => '+1 555 0100',
                'primary_category' => ['name' => 'categories/gcid:plumber', 'displayName' => 'Plumber'],
                'address' => ['regionCode' => 'US', 'locality' => 'Chicago'],
                'service_items' => [['freeFormServiceItem' => ['label' => ['displayName' => 'Water Heater Repair']]]],
            ],
            'expires_at' => now()->addDay(),
        ]);
        GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'opportunity_key' => 'opportunity-measurement',
            'snapshot_id' => 'snapshot-1',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => 'fingerprint-1',
            'type' => GrowthOpportunityEngine::TYPE_UNMEASURED_OFFERING,
            'opportunity_category' => 'measurement',
            'offering' => 'Water Heater Repair',
            'title' => 'Measure water heater repair visibility',
            'summary' => 'Confirmed service without a ranking measurement.',
            'why_it_matters' => 'Local customers search for this service.',
            'evidence' => ['offering' => 'Water Heater Repair', 'service_available' => true],
            'score' => 65,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 65],
            'confidence' => 70,
            'priority' => 'medium',
            'lifecycle_state' => 'detected',
            'detected_at' => now(),
        ]);

        $topics = app(ContentManagerService::class)->topics($location);

        $this->assertTrue($topics->contains(fn (array $topic): bool => $topic['related_service'] === 'Water Heater Repair'));
    }

    public function test_descriptive_call_to_action_is_not_treated_as_native_button_text(): void
    {
        [$location, $manager] = $this->scenario();

        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                'draft' => [
                    'headline' => 'Water heater repair help in Chicago',
                    'body' => 'We help Chicago homeowners get their water heater repaired.',
                    'call_to_action' => 'Call Test Plumbing to schedule water heater repair at a time that suits you.',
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
        $this->assertGreaterThan(50, mb_strlen($item->call_to_action));
        $this->assertNull($item->cta_type);
    }

    public function test_article_with_unsupported_claim_is_withheld(): void
    {
        [$location, $manager] = $this->scenario();

        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftWebsiteArticle')->once()->andReturn([
                'draft' => [
                    'title' => 'Water heater maintenance',
                    'summary' => 'A useful guide.',
                    'outline' => ['Why it matters'],
                    'article' => str_repeat('We guarantee the best water heater maintenance in Chicago. ', 30),
                ],
                'model' => 'deepseek-flash',
                'prompt_version' => 1,
                'effective_prompt' => 'SYSTEM prompt',
                'input_tokens' => 100,
                'output_tokens' => 300,
                'cost_usd' => 0.002,
            ]));

        $this->expectException(InvalidArgumentException::class);

        app(ContentManagerService::class)->generateArticle($location, $manager, 'Water heater maintenance', 'Water Heater Repair');
    }

    public function test_review_driven_topic_generates_educational_content_with_source_evidence(): void
    {
        [$location, $manager] = $this->scenario();

        $this->mock(ContentDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draftPost')->once()->andReturn([
                'draft' => [
                    'headline' => 'What to expect with appointment scheduling',
                    'body' => 'We explain how scheduling works so you know what to expect.',
                    'call_to_action' => 'Contact us',
                ],
                'model' => 'deepseek-flash',
                'prompt_version' => 1,
                'effective_prompt' => 'SYSTEM prompt',
                'input_tokens' => 100,
                'output_tokens' => 80,
                'cost_usd' => 0.001,
            ]));

        $item = app(ContentManagerService::class)->generateReviewDrivenDraft(
            $location,
            $manager,
            'What to expect with appointment scheduling',
            'Help customers set accurate expectations.',
            '',
            'Review theme: scheduling (2 anonymized mentions)',
        );

        $this->assertSame('educational_post', $item->content_type);
        $this->assertSame('Review theme: scheduling (2 anonymized mentions)', data_get($item->evidence, 'source_evidence'));
    }

    public function test_rejected_topic_is_not_repeated(): void
    {
        [$location, $manager] = $this->scenario();
        $item = BusinessContentItem::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'content_type' => 'gbp_post',
            'status' => 'rejected',
            'title' => 'Questions to ask about Water Heater Repair',
            'related_service' => 'Water Heater Repair',
            'dedupe_key' => hash('sha256', $location->getKey().'|gbp_post|'.Str::slug('Water Heater Repair').'|'.Str::slug('Questions to ask about Water Heater Repair')),
        ]);

        $topic = app(ContentManagerService::class)->topics($location)->firstWhere('related_service', 'Water Heater Repair');

        $this->assertNotSame('Questions to ask about Water Heater Repair', $topic['topic']);
        $this->assertSame('rejected', $item->refresh()->status);
    }

    public function test_confirmed_service_is_eligible_for_content_topics(): void
    {
        [$location] = $this->scenario();
        $this->contentOpportunity(
            $location,
            GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
            'confirmed',
            'Water Heater Repair',
        );
        GrowthOpportunityDecision::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'team_id' => $location->bundle_team_id,
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'subject_type' => 'service',
            'subject_key' => 'Water Heater Repair',
            'decision' => GrowthOpportunityDecision::YES,
            'decided_at' => now(),
        ]);

        $topics = app(ContentManagerService::class)->topics($location);

        $this->assertTrue($topics->contains(fn (array $topic): bool => $topic['related_service'] === 'Water Heater Repair'));
    }

    public function test_declined_service_is_suppressed_from_content_topics(): void
    {
        [$location] = $this->scenario();
        $this->contentOpportunity($location, 'competitor_gap', 'confirmed', 'Water Heater Repair');
        GrowthOpportunityDecision::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'team_id' => $location->bundle_team_id,
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'subject_type' => 'service',
            'subject_key' => 'Water Heater Repair',
            'decision' => GrowthOpportunityDecision::NO,
            'decided_at' => now(),
        ]);

        $topics = app(ContentManagerService::class)->topics($location);

        $this->assertFalse($topics->contains(fn (array $topic): bool => $topic['related_service'] === 'Water Heater Repair'));
    }

    public function test_updated_owner_decision_changes_future_content_topics(): void
    {
        [$location] = $this->scenario();
        $this->contentOpportunity(
            $location,
            GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
            'confirmed',
            'Water Heater Repair',
        );
        $attributes = [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'team_id' => $location->bundle_team_id,
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'subject_type' => 'service',
            'subject_key' => 'Water Heater Repair',
        ];
        GrowthOpportunityDecision::query()->create([...$attributes, 'decision' => GrowthOpportunityDecision::YES, 'decided_at' => now()]);

        $this->assertTrue(app(ContentManagerService::class)->topics($location)->contains(fn (array $topic): bool => $topic['related_service'] === 'Water Heater Repair'));

        GrowthOpportunityDecision::query()->updateOrCreate([
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'subject_type' => 'service',
            'subject_key' => 'Water Heater Repair',
        ], [
            ...$attributes,
            'decision' => GrowthOpportunityDecision::NO,
            'decided_at' => now()->addSecond(),
        ]);

        $this->assertFalse(app(ContentManagerService::class)->topics($location)->contains(fn (array $topic): bool => $topic['related_service'] === 'Water Heater Repair'));
    }

    public function test_differently_cased_service_opportunities_produce_one_content_topic(): void
    {
        [$location] = $this->scenario();
        $this->contentOpportunity($location, GrowthOpportunityEngine::TYPE_COMPETITOR_GAP, 'confirmed', 'Water Heater Repair');
        $this->contentOpportunity($location, GrowthOpportunityEngine::TYPE_COMPETITOR_GAP, 'confirmed', 'Water heater repair');

        $topics = app(ContentManagerService::class)->topics($location);
        $matching = $topics->filter(fn (array $topic): bool => mb_strtolower(trim((string) $topic['related_service'])) === 'water heater repair');

        $this->assertSame(1, $matching->count());
        $this->assertSame('Water Heater Repair', $matching->first()['related_service']);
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
        $this->assertTrue($payload['external_publishing_supported']);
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
                'primary_phone' => '+1 555 0100',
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
        GrowthOpportunityDecision::query()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'location:'.$location->getKey(),
            'subject_type' => 'service',
            'subject_key' => 'Water Heater Repair',
            'decision' => GrowthOpportunityDecision::YES,
            'decided_at' => now(),
        ]);

        return [$location, $manager];
    }

    private function contentOpportunity(Location $location, string $type, string $lifecycle, string $offering): GrowthOpportunity
    {
        return GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'opportunity_key' => 'opportunity-'.Str::uuid(),
            'snapshot_id' => 'snapshot-1',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => 'fingerprint-1',
            'type' => $type,
            'opportunity_category' => $type === GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE ? 'confirmation' : 'market',
            'offering' => $offering,
            'title' => 'Improve '.$offering,
            'summary' => 'Content topic opportunity.',
            'why_it_matters' => 'Local customers search for this service.',
            'evidence' => ['offering' => $offering, 'service_available' => true],
            'score' => 70,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 70],
            'confidence' => 70,
            'priority' => 'medium',
            'lifecycle_state' => $lifecycle,
            'detected_at' => now(),
        ]);
    }
}
