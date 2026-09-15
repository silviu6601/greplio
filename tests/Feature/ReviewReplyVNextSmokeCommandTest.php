<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyContextBuilder;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyDirectContactResolver;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyPromptBuilder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/**
 * Step 25B — the vNext smoke command must be safe and controlled: the dry run
 * picks one review per bucket (detailed positive, mixed, negative, rating-only)
 * and makes no AI call, and the vNext context carries verified category,
 * sensitivity and repetition context.
 */
class ReviewReplyVNextSmokeCommandTest extends FeatureTest
{
    public function test_dry_run_selects_the_four_buckets_without_any_ai_call(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $this->review($tenant->id, $location->id, 5, str_repeat('The skyline view and the attentive service were outstanding. ', 3));
        $this->review($tenant->id, $location->id, 3, 'The food was great but the service was slow and the table was not ready.');
        $this->review($tenant->id, $location->id, 1, 'The waiter was rude and we waited far too long for a simple drink order.');
        $this->review($tenant->id, $location->id, 5, null);

        Artisan::call('greplio:review-reply-vnext-smoke', [
            '--tenant' => $tenant->id,
            '--dry-run' => true,
            '--no-write' => true,
        ]);

        $output = Artisan::output();

        foreach (['detailed_positive', 'mixed', 'negative', 'rating_only'] as $bucket) {
            $this->assertStringContainsString($bucket, $output);
        }

        $this->assertStringContainsString('CURRENT GREPLIO REPLY', $output);
        $this->assertStringContainsString('[dry run: no AI call was made]', $output);
        Http::assertNothingSent();
    }

    public function test_vnext_context_carries_verified_category_repetition_and_sensitivity(): void
    {
        $context = app(ReviewReplyContextBuilder::class)->build(
            [
                'review_id' => 42,
                'rating' => 4,
                'review_text' => 'Lovely food, but the wait was long.',
                'original_language' => 'English',
                'location' => ['id' => 12, 'name' => 'RoofTop at Exchange Place', 'city' => 'Jersey City', 'state' => 'NJ', 'country' => 'US'],
                'risk' => ['risk_level' => 'high', 'risk_score' => 80, 'category' => 'service', 'complaint_categories' => ['wait time']],
                'reportability' => ['status' => 'not_reportable'],
                'analysis' => ['sentiment' => 'mixed'],
            ],
            [],
            ['Thank you for the 5-star rating!'],
            [
                'business_name' => 'RoofTop at Exchange Place',
                'address' => '1 Exchange Pl, Jersey City, NJ 07302',
                'primary_category' => 'Lounge bar',
                'additional_categories' => ['Restaurant'],
            ],
        );

        $this->assertSame('verified', $context['context_trust']['level']);
        $this->assertSame('Lounge bar', $context['business']['primary_category']);
        $this->assertSame(['Restaurant'], $context['business']['additional_categories']);
        $this->assertSame('high', $context['sensitivity']['risk_level']);
        $this->assertTrue($context['sensitivity']['sensitive_case_context']);
        $this->assertCount(1, $context['recent_replies_to_avoid_repeating']);
        $this->assertStringContainsString('generic reply is a quality failure', implode(' ', $context['instruction_reminders']));
        $this->assertStringContainsString('never map it mechanically from the star rating', implode(' ', $context['instruction_reminders']));
    }

    public function test_context_trust_withholds_a_city_that_conflicts_with_the_verified_profile(): void
    {
        $context = app(ReviewReplyContextBuilder::class)->build(
            [
                'review_id' => 88,
                'rating' => 4,
                'review_text' => 'Lovely evening, thank you.',
                'original_language' => 'English',
                'location' => ['id' => 10, 'name' => 'Berăria Veche', 'city' => 'Miami', 'state' => 'IS', 'country' => 'RO'],
            ],
            [],
            [],
            [
                'business_name' => 'Berăria Veche',
                'address' => 'Strada Sărărie 212, 700452 Iași',
                'primary_category' => 'restaurant',
                'additional_categories' => [],
            ],
        );

        $this->assertSame('conflicting', $context['context_trust']['level']);
        $this->assertTrue($context['context_trust']['local_context_withheld']);
        $this->assertNull($context['business']['city']);
        $this->assertNull($context['business']['state']);
        $this->assertStringContainsString('city_conflicts_with_verified_profile', implode(' ', $context['context_trust']['warnings']));
        $this->assertStringContainsString('Do not mention any city', implode(' ', $context['instruction_reminders']));
    }

    public function test_verified_profile_context_keeps_the_city(): void
    {
        $context = app(ReviewReplyContextBuilder::class)->build(
            [
                'review_id' => 107,
                'rating' => 5,
                'review_text' => null,
                'location' => ['id' => 12, 'name' => 'RoofTop at Exchange Place', 'city' => 'Jersey City', 'state' => 'NJ', 'country' => 'US'],
            ],
            [],
            [],
            [
                'business_name' => 'RoofTop at Exchange Place',
                'address' => '1 Exchange Pl, Jersey City, NJ 07302',
                'primary_category' => 'Lounge bar',
                'additional_categories' => ['Restaurant'],
            ],
        );

        $this->assertSame('verified', $context['context_trust']['level']);
        $this->assertSame('Jersey City', $context['business']['city']);
        $this->assertFalse($context['context_trust']['local_context_withheld']);
    }

    public function test_direct_contact_requires_a_verified_channel(): void
    {
        $resolver = new ReviewReplyDirectContactResolver;

        $none = $resolver->resolve(null, [], []);
        $this->assertFalse($none['available']);
        $this->assertNull($none['channel_type']);
        $this->assertNull($none['label']);

        // A configured "management team" label without any channel is NOT a destination.
        $labelOnly = $resolver->resolve(null, [], ['offline_resolution_enabled' => true, 'reply_contact_label' => 'management team']);
        $this->assertFalse($labelOnly['available']);
        $this->assertNull($labelOnly['label']);

        $profilePhone = $resolver->resolve(['phone' => '+40232464632'], [], []);
        $this->assertTrue($profilePhone['available']);
        $this->assertSame('phone', $profilePhone['channel_type']);
        $this->assertSame('verified_profile', $profilePhone['source']);

        $configuredEmail = $resolver->resolve(null, [], [
            'offline_resolution_enabled' => true,
            'reply_contact_email' => 'manager@example.test',
            'reply_contact_label' => 'management team',
        ]);
        $this->assertTrue($configuredEmail['available']);
        $this->assertSame('email', $configuredEmail['channel_type']);
        $this->assertSame('management team', $configuredEmail['label']);
        $this->assertSame('configured_reply_contact', $configuredEmail['source']);

        $offlineDisabled = $resolver->resolve(null, [], [
            'offline_resolution_enabled' => false,
            'reply_contact_email' => 'manager@example.test',
        ]);
        $this->assertFalse($offlineDisabled['available']);

        $websiteOnly = $resolver->resolve(['website' => 'https://rooftopbarsnyc.com/'], [], []);
        $this->assertTrue($websiteOnly['available']);
        $this->assertSame('website', $websiteOnly['channel_type']);
    }

    public function test_prompts_and_dimensions_cover_unsupported_business_inference(): void
    {
        $prompts = new ReviewReplyPromptBuilder;

        $this->assertArrayHasKey('no_unsupported_business_inference', $prompts->judgeSchema()['properties']);

        $generator = $prompts->generatorSystemPrompt();
        $this->assertStringContainsString('customer claim ≠ business fact', $generator);
        $this->assertStringContainsString('Thanks for recognising Melly and the service she gave you.', $generator);
        $this->assertStringContainsString('business.direct_contact.available', $generator);
        $this->assertStringContainsString('never say "contact our management team directly"', $generator);

        $judge = $prompts->judgeSystemPrompt();
        $this->assertStringContainsString('no_unsupported_business_inference', $judge);
        $this->assertStringContainsString('business.direct_contact.available', $judge);
        $this->assertStringContainsString('must not be penalised', $judge);
    }

    public function test_generator_structured_output_requires_the_sensitive_flag(): void
    {
        $schema = (new ReviewReplyPromptBuilder)->generatorSchema();

        $this->assertContains('sensitive', $schema['required']);
        $this->assertSame('boolean', $schema['properties']['sensitive']['type']);

        foreach ([
            'review_type',
            'relationship_goal',
            'cta_strategy',
            'cta_present',
            'review_highlights',
            'business_facts_used',
            'local_relevance_used',
            'reply',
        ] as $field) {
            $this->assertArrayHasKey($field, $schema['properties']);
        }
    }

    private function review(int $tenantId, int $locationId, int $rating, ?string $text): void
    {
        $review = Review::factory()->create([
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'rating' => $rating,
            'review_text' => $text,
            'external_review_id' => 'smoke-'.uniqid(),
            'provider_slug' => 'dataforseo',
        ]);

        ReviewReplyDraft::factory()->create([
            'tenant_id' => $tenantId,
            'location_id' => $locationId,
            'review_id' => $review->id,
            'draft_text' => 'Thank you for your feedback. We hope to see you again.',
            'source' => 'openai',
            'status' => 'pending_review',
        ]);
    }
}
