<?php

namespace Tests\Feature;

use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiCostReservation;
use App\Models\BusinessReview;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\LocationAccessService;
use App\Services\ReviewManager\ReviewIngestionService;
use App\Services\ReviewManager\ReviewReplyService;
use App\Services\ReviewManager\SensitiveReviewGuard;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class ReviewIntelligenceTest extends FeatureTest
{
    /** @var array<int, int> */
    private array $cleanupTenants = [];

    protected function tearDown(): void
    {
        if ($this->cleanupTenants !== []) {
            BusinessReview::query()->whereIn('tenant_id', $this->cleanupTenants)->forceDelete();
            Location::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            Tenant::query()->whereIn('id', $this->cleanupTenants)->delete();
        }

        parent::tearDown();
    }

    public function test_sensitive_review_classification_flags_manual_handling_and_private_data(): void
    {
        $guard = app(SensitiveReviewGuard::class);

        $this->assertSame('routine', $guard->classify('Great service, thank you.')['level']);
        $this->assertSame('manual', $guard->classify('The doctor gave me the wrong treatment and my diagnosis was mishandled.')['level']);
        $this->assertTrue($guard->classify('Call me at 312-555-0185 about my refund.')['attention_required']);
        $this->assertSame('ro', $guard->language('Mulțumesc, serviciul a fost foarte bun.'));
        $this->assertSame('es', $guard->language('Esperé una hora y nadie me explicó nada.'));
        $this->assertSame('en', $guard->language('The team was kind and explained everything.'));
    }

    public function test_review_ingestion_upserts_and_preserves_a_newer_owner_reply(): void
    {
        $location = $this->connectedLocation();
        $service = app(ReviewIngestionService::class);
        $first = [
            ['externalReviewId' => 'g1', 'id' => 'b1', 'starRating' => 5, 'comment' => 'Fast and friendly.', 'createTime' => '2026-12-01T10:00:00Z', 'updateTime' => '2026-12-01T10:00:00Z', 'reviewReplyComment' => 'Thank you!', 'reviewReplyUpdatedAt' => '2026-12-01T11:00:00Z'],
        ];
        $second = [
            ['externalReviewId' => 'g1', 'id' => 'b1', 'starRating' => 5, 'comment' => 'Fast and friendly.', 'createTime' => '2026-12-01T10:00:00Z', 'updateTime' => '2026-12-01T10:00:00Z', 'reviewReplyComment' => 'Stale reply', 'reviewReplyUpdatedAt' => '2026-12-01T09:00:00Z'],
        ];

        $service->applyRows($location, $first);
        $service->applyRows($location, $second);

        $review = BusinessReview::query()->where('location_id', $location->getKey())->where('external_review_id', 'g1')->first();
        $this->assertInstanceOf(BusinessReview::class, $review);
        $this->assertSame('Thank you!', $review->owner_reply);
        $this->assertSame(1, BusinessReview::query()->where('location_id', $location->getKey())->count());
    }

    public function test_review_ingestion_does_not_mark_reviews_deleted_for_an_incomplete_list(): void
    {
        $location = $this->connectedLocation();
        $service = app(ReviewIngestionService::class);
        $service->applyRows($location, [
            ['externalReviewId' => 'g1', 'id' => 'b1', 'starRating' => 4, 'comment' => 'Good.', 'createTime' => '2026-12-01T10:00:00Z', 'updateTime' => '2026-12-01T10:00:00Z'],
            ['externalReviewId' => 'g2', 'id' => 'b2', 'starRating' => 3, 'comment' => 'Okay.', 'createTime' => '2026-12-02T10:00:00Z', 'updateTime' => '2026-12-02T10:00:00Z'],
        ]);

        $service->applyRows($location, [
            ['externalReviewId' => 'g1', 'id' => 'b1', 'starRating' => 4, 'comment' => 'Good.', 'createTime' => '2026-12-01T10:00:00Z', 'updateTime' => '2026-12-01T10:00:00Z'],
        ]);

        $this->assertSame(2, BusinessReview::query()->where('location_id', $location->getKey())->count());
    }

    public function test_reply_approval_edit_invalidation_and_duplicate_submission_prevention(): void
    {
        [$location, $manager] = $this->managedLocation();
        $review = BusinessReview::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'provider_review_id' => 'b1',
            'external_review_id' => 'g1',
            'rating' => 2,
            'text' => 'The appointment took too long.',
            'language' => 'en',
            'content_hash' => hash('sha256', 'review'),
            'suggested_reply' => 'Thank you for letting us know. We are sorry the wait frustrated you.',
            'suggested_reply_hash' => hash('sha256', 'Thank you for letting us know. We are sorry the wait frustrated you.'),
            'reply_status' => 'awaiting_approval',
            'sensitivity' => 'routine',
        ]);
        $service = app(ReviewReplyService::class);

        $service->approve($review, $manager);
        $this->assertSame('approved', $review->reply_status);

        $service->edit($review, $manager, 'We appreciate your patience and are sorry the wait was long.');
        $this->assertSame('awaiting_approval', $review->reply_status);
        $this->assertNull($review->approved_reply);

        $service->approve($review, $manager);
        config()->set('services.profile_optimization.public_write_enabled', true);
        $this->mock(BundleSocialClient::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('updateGoogleReviewReply')->once()->andReturn(['id' => 'reply-1']));

        $service->submit($review, $manager);
        $this->assertSame('submitted', $review->refresh()->reply_status);

        $this->expectException(\LogicException::class);
        $service->submit($review, $manager);
    }

    public function test_a_reply_that_rewords_a_declined_service_is_neither_saved_nor_approved(): void
    {
        [$location, $manager] = $this->managedLocation();
        $review = BusinessReview::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'provider_review_id' => 'b3',
            'external_review_id' => 'g3',
            'rating' => 5,
            'text' => 'The technician explained everything clearly and left the house spotless.',
            'language' => 'en',
            'content_hash' => hash('sha256', 'review'),
            'reply_status' => 'unanswered',
            'sensitivity' => 'routine',
        ]);
        $feature = AiBrainFeature::query()->firstOrCreate(
            ['key' => 'review_replies'],
            [
                'name' => 'Review replies',
                'description' => 'Review replies',
                'implementation_status' => 'pilot',
            ],
        );
        AiBrainPrompt::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'key' => 'review_reply_generation',
            'version' => 98,
            'title' => 'Review reply generation',
            'body' => 'Draft a reply.',
            'purpose' => 'Draft a reply.',
            'system_template' => 'Draft a safe, natural reply.',
            'user_template' => "Business: {{business_name}}\nRating: {{rating}}\nReview: {{review}}\nLanguage: {{language}}\n\nKnowledge:\n{{knowledge}}",
            'variables' => ['business_name', 'rating', 'review', 'language', 'knowledge'],
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{"reply":"Thank you. Come back and let us whiten your teeth."}',
                structured: ['reply' => 'Thank you. Come back and let us whiten your teeth.'],
                inputTokens: 100,
                outputTokens: 40,
                estimatedCost: 0.001,
            )));
        $this->mock(BudgetGuard::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('reserveOperation')->once()->andReturn(new AiCostReservation([
                'uuid' => (string) Str::uuid(),
                'ai_brain_feature_id' => $feature->getKey(),
                'operation' => 'review_reply_draft',
                'status' => 'reserved',
                'reserved_cost_usd' => 0.001,
                'expires_at' => now()->addMinutes(15),
            ]))
            ->shouldReceive('settleSuccess')->once()
            ->shouldReceive('settleFailure')->zeroOrMoreTimes());

        GrowthOpportunityDecision::query()->create([
            'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(), 'scope_key' => 'location:'.$location->getKey(), 'business_key' => 'location:'.$location->getKey(),
            'subject_type' => 'service', 'subject_key' => 'Teeth whitening', 'decision' => GrowthOpportunityDecision::NO, 'decided_at' => now(),
        ]);
        $service = app(ReviewReplyService::class);

        try {
            $service->draft($review, $manager);
            $this->fail('The reply names a declined service.');
        } catch (\LogicException) {
            $this->assertNull($review->refresh()->suggested_reply);
        }

        // A draft written before the owner said no is checked again at approval.
        $review->forceFill(['reply_status' => 'awaiting_approval', 'suggested_reply' => 'Let us whiten your teeth.'])->save();
        $this->expectException(\LogicException::class);
        $service->approve($review, $manager);
    }

    public function test_managed_reply_draft_uses_configured_prompt_and_persists_hash(): void
    {
        [$location, $manager] = $this->managedLocation();
        $review = BusinessReview::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'provider_review_id' => 'b2',
            'external_review_id' => 'g2',
            'rating' => 5,
            'text' => 'The technician explained everything clearly and left the house spotless.',
            'language' => 'en',
            'content_hash' => hash('sha256', 'review'),
            'reply_status' => 'unanswered',
            'sensitivity' => 'routine',
        ]);
        $feature = AiBrainFeature::query()->firstOrCreate(
            ['key' => 'review_replies'],
            [
                'name' => 'Review replies',
                'description' => 'Review replies',
                'implementation_status' => 'pilot',
            ],
        );
        AiBrainPrompt::query()->create([
            'ai_brain_feature_id' => $feature->getKey(),
            'key' => 'review_reply_generation',
            'version' => 99,
            'title' => 'Review reply generation',
            'body' => 'Draft a reply.',
            'purpose' => 'Draft a reply.',
            'system_template' => 'Draft a safe, natural reply.',
            'user_template' => "Business: {{business_name}}\nRating: {{rating}}\nReview: {{review}}\nLanguage: {{language}}\n\nKnowledge:\n{{knowledge}}",
            'variables' => ['business_name', 'rating', 'review', 'language', 'knowledge'],
            'status' => 'active',
            'is_active' => true,
        ]);

        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->once()->andReturn(new AiProviderResult(
                provider: 'deepseek',
                model: 'deepseek-flash',
                protocol: 'responses',
                content: '{"reply":"Thank you for sharing that. We are glad the visit felt clear and tidy."}',
                structured: ['reply' => 'Thank you for sharing that. We are glad the visit felt clear and tidy.'],
                inputTokens: 100,
                outputTokens: 40,
                estimatedCost: 0.001,
            )));
        $this->mock(BudgetGuard::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('reserveOperation')->once()->andReturn(new AiCostReservation([
                'uuid' => (string) Str::uuid(),
                'ai_brain_feature_id' => $feature->getKey(),
                'operation' => 'review_reply_draft',
                'status' => 'reserved',
                'reserved_cost_usd' => 0.001,
                'expires_at' => now()->addMinutes(15),
            ]))
            ->shouldReceive('settleSuccess')->once()
            ->shouldReceive('settleFailure')->never());

        app(ReviewReplyService::class)->draft($review, $manager);

        $this->assertSame('awaiting_approval', $review->reply_status);
        $this->assertSame(hash('sha256', $review->suggested_reply), $review->suggested_reply_hash);
        $this->assertArrayHasKey('prompt_version', $review->evidence);
    }

    private function connectedLocation(): Location
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();

        return Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Test Business',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
    }

    /**
     * @return array{0: Location, 1: User}
     */
    private function managedLocation(): array
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Test Business',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);

        return [$location, $manager];
    }
}
