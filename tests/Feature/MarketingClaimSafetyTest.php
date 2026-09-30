<?php

namespace Tests\Feature;

use App\Constants\MarketingPostStatus;
use App\Models\MarketingPost;
use App\Models\MarketingPostVariant;
use App\Services\Greplio\Marketing\MarketingAntiRepetitionService;
use App\Services\Greplio\Marketing\MarketingClaimValidator;
use App\Services\Greplio\Marketing\MarketingSocialContentGenerator;

class MarketingClaimSafetyTest extends MarketingTestCase
{
    private function validator(): MarketingClaimValidator
    {
        return app(MarketingClaimValidator::class);
    }

    public function test_guaranteed_ranking_claim_is_rejected(): void
    {
        $result = $this->validator()->validate('Greplio guarantees higher rankings for every location.');

        $this->assertFalse($result['ok']);
        $this->assertContains('guarantee_language', $result['hard_failures']);
    }

    public function test_guaranteed_review_growth_claim_is_rejected(): void
    {
        $result = $this->validator()->validate('This will double your reviews in 30 days.');

        $this->assertFalse($result['ok']);
        $this->assertContains('guaranteed_review_growth', $result['hard_failures']);
    }

    public function test_guaranteed_review_removal_claim_is_rejected(): void
    {
        $result = $this->validator()->validate('We guarantee we will remove negative reviews.');

        $this->assertFalse($result['ok']);
        $this->assertContains('review_removal_guarantee', $result['hard_failures']);
    }

    public function test_get_more_five_star_reviews_phrasing_is_rejected(): void
    {
        $result = $this->validator()->validate('Get more 5-star reviews with Greplio.');

        $this->assertFalse($result['ok']);
        $this->assertContains('get_more_five_star_reviews', $result['hard_failures']);
    }

    public function test_fabricated_customer_result_is_rejected(): void
    {
        $result = $this->validator()->validate('Our customer said Greplio increased revenue by 40%.');

        $this->assertFalse($result['ok']);
        $this->assertContains('fabricated_testimonial', $result['hard_failures']);
    }

    public function test_fabricated_statistic_is_rejected(): void
    {
        $result = $this->validator()->validate('Teams see 32% more positive reviews after switching.');

        $this->assertFalse($result['ok']);
        $this->assertContains('fabricated_statistic', $result['hard_failures']);
    }

    public function test_unsupported_greplio_platform_feature_is_rejected(): void
    {
        $result = $this->validator()->validate('Connect Greplio to Facebook and Instagram to publish everywhere.');

        $this->assertFalse($result['ok']);
        $this->assertNotEmpty(array_filter(
            $result['hard_failures'],
            static fn (string $rule): bool => str_starts_with($rule, 'unsupported_platform')
                || str_starts_with($rule, 'forbidden_claim:facebook'),
        ));
    }

    public function test_auto_posted_review_replies_claim_is_rejected(): void
    {
        $result = $this->validator()->validate('Greplio automatically publishes review replies for you.');

        $this->assertFalse($result['ok']);
        $this->assertContains('automatic_review_replies', $result['hard_failures']);
    }

    public function test_review_gating_claim_is_rejected(): void
    {
        $result = $this->validator()->validate('Only ask happy customers for reviews with review gating.');

        $this->assertFalse($result['ok']);
        $this->assertContains('review_gating', $result['hard_failures']);
    }

    public function test_acceptable_grounded_copy_passes(): void
    {
        $copy = implode("\n", [
            'Greplio helps multi-location teams spot recurring customer problems across locations.',
            'Review reply drafts can reduce the manual work involved in responding consistently.',
            'Monitoring profile health can help teams notice missing or outdated business information.',
            'Greplio does not guarantee rankings, review growth or review removal.',
        ]);

        $result = $this->validator()->validate($copy);

        $this->assertTrue($result['ok'], implode(',', $result['hard_failures']));
    }

    public function test_labelled_illustrative_scenario_is_accepted(): void
    {
        $copy = 'Illustrative example: one location has a profile problem while another has a recurring service complaint. HQ should not have to open five Google profiles to understand what needs attention.';

        $result = $this->validator()->validate($copy);

        $this->assertTrue($result['ok'], implode(',', $result['hard_failures']));
    }

    public function test_cta_rules_require_a_valid_url(): void
    {
        $post = $this->marketingPost([
            'cta_text' => 'See how Greplio works',
            'cta_url' => 'javascript:alert(1)',
            'status' => MarketingPostStatus::READY->value,
        ]);

        $result = $this->validator()->validatePost($post);

        $this->assertFalse($result['ok']);
        $this->assertContains('cta_url_invalid', $result['hard_failures']);
    }

    public function test_platform_limits_are_enforced_on_variants(): void
    {
        $post = $this->marketingPost(['target_platforms' => ['X']]);

        // Simulates an admin editing a variant past the platform limit (the
        // builder clamps generated copy, but manual edits must still fail).
        MarketingPostVariant::query()->create([
            'marketing_post_id' => $post->getKey(),
            'platform' => 'X',
            'text' => str_repeat('a', 400),
            'status' => 'ready',
        ]);

        $result = $this->validator()->validatePost($post->refresh());

        $this->assertFalse($result['ok']);
        $this->assertContains('platform_limit:X', $result['hard_failures']);
    }

    public function test_duplicate_topics_are_detected_deterministically(): void
    {
        $service = app(MarketingAntiRepetitionService::class);

        $existing = ['Why review reply drafts still need human judgment'];

        $this->assertTrue($service->isDuplicate('Why review reply drafts still need human judgment', $existing));
        $this->assertFalse($service->isDuplicate('How multi-location teams spot customer problems earlier', $existing));
    }

    public function test_generated_content_that_repeats_a_recent_topic_is_rejected(): void
    {
        MarketingPost::query()->create([
            'internal_title' => 'Why review reply drafts still need human judgment',
            'topic' => 'Human judgment in review replies',
            'status' => MarketingPostStatus::DRAFT->value,
            'source' => 'manual',
            'target_platforms' => ['LINKEDIN'],
        ]);

        $this->fakeDeepSeekStructured($this->socialPayload([
            'internal_title' => 'Why review reply drafts still need human judgment',
        ]));

        $post = $this->marketingPost();
        $result = app(MarketingSocialContentGenerator::class)->generate($post, ['max_regenerations' => 0]);

        $this->assertFalse($result['ok']);
        $this->assertSame('duplicate_topic', $result['error']);
    }
}
