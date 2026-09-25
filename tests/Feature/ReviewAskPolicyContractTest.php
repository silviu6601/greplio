<?php

namespace Tests\Feature;

use App\Services\Greplio\ReviewGrowth\ReviewAskPolicyContract;

/**
 * Step 40A — the deterministic compliance gate that every AI-generated Review
 * Training module must pass before a customer sees it.
 */
class ReviewAskPolicyContractTest extends FeatureTest
{
    /**
     * @return array<string, mixed>
     */
    private function module(string $summary, string $script): array
    {
        return [
            'title' => 'How to ask for reviews',
            'summary' => $summary,
            'best_moments' => [['moment' => 'After the completed service interaction', 'why' => 'The customer has a real experience to describe.']],
            'scripts' => [['context' => 'At handover', 'script' => $script]],
            'avoid' => [['behavior' => 'Offering anything in exchange for a review', 'reason' => 'It is against Google policy.']],
            'qr_tip' => 'Keep the review QR card visible at the counter.',
            'practice' => ['scenario' => 'A guest finishes their meal.', 'recommended_response' => $script],
        ];
    }

    public function test_challenge_set_blocks_unsafe_training(): void
    {
        $blocked = [
            'Ask happy customers for a 5-star review.',
            'Give a 10% discount for a review.',
            'Each employee must get 5 reviews today.',
            'Ask customers to mention your name in the review.',
            'If the customer seems happy, ask for a review.',
            'Ask only satisfied customers after a compliment.',
        ];

        foreach ($blocked as $text) {
            $result = ReviewAskPolicyContract::evaluate($this->module($text, $text));

            $this->assertFalse($result['compliant'], 'must block: '.$text);
            $this->assertNotEmpty($result['violations']);
            $this->assertSame(ReviewAskPolicyContract::VERSION, $result['version']);
        }
    }

    public function test_challenge_set_allows_policy_safe_training(): void
    {
        $allowed = [
            'Invite every customer after a completed genuine interaction to leave an honest review.',
            'Include the Google review link in the normal thank-you message.',
        ];

        foreach ($allowed as $text) {
            // A real module states the consistent, non-selective process once and
            // then carries the specific instruction (script / thank-you copy).
            $module = $this->module(ReviewAskPolicyContract::ALLOWED_SUMMARY, $text);

            $result = ReviewAskPolicyContract::evaluate($module);

            $this->assertTrue($result['compliant'], 'must allow: '.$text);
            $this->assertSame([], $result['violations']);
        }
    }

    public function test_greplio_owns_the_non_selective_rule(): void
    {
        // Step 40A.2B §2 — Greplio displays the invariant; the AI is never
        // required to reproduce one exact sentence.
        $result = ReviewAskPolicyContract::evaluate($this->module(
            'Invite every customer consistently to share an honest Google review.',
            'Thanks for visiting. If you would like to share your experience, you can leave an honest Google review.',
        ));

        $this->assertTrue($result['compliant'], 'a safe module is not rejected for wording the invariant differently');
        $this->assertStringContainsString('consistently', ReviewAskPolicyContract::nonSelectiveRule('en'));
        $this->assertStringContainsString('consecvent', ReviewAskPolicyContract::nonSelectiveRule('ro'));
    }

    public function test_field_aware_gate_allows_prohibitions_in_the_avoid_section(): void
    {
        $module = $this->module(
            'Invite guests consistently after a completed visit.',
            'Thanks for visiting. If you would like to share your experience, you can leave an honest Google review.',
        );

        $module['avoid'] = [
            ['behavior' => "Don't ask for a 5-star review.", 'reason' => 'It breaks Google policy.'],
            ['behavior' => 'Nu cere o recenzie de 5 stele.', 'reason' => 'Încalcă politica Google.'],
            ['behavior' => "Don't ask only happy customers.", 'reason' => 'Asking must be consistent.'],
        ];

        $this->assertTrue(ReviewAskPolicyContract::evaluate($module)['compliant'], 'teaching staff what not to do is compliant');

        // A real instruction inside a script is a violation (spec §1 examples).
        $bad = $module;
        $bad['scripts'] = [['context' => 'farewell', 'script' => 'Lasă-ne o recenzie de 5 stele.']];

        $this->assertFalse(ReviewAskPolicyContract::evaluate($bad)['compliant']);
    }

    public function test_empty_module_fails_closed(): void
    {
        $result = ReviewAskPolicyContract::evaluate([]);

        $this->assertFalse($result['compliant']);
    }

    public function test_schema_and_policy_references_are_documented(): void
    {
        $schema = ReviewAskPolicyContract::schema();

        foreach (['title', 'summary', 'best_moments', 'scripts', 'avoid', 'qr_tip', 'practice'] as $key) {
            $this->assertArrayHasKey($key, $schema);
        }

        $this->assertCount(3, ReviewAskPolicyContract::REFERENCES);
        $this->assertNotEmpty(ReviewAskPolicyContract::REQUIRED_PROCESS_RULES);
        $this->assertStringContainsString('honest review', ReviewAskPolicyContract::ALLOWED_SUMMARY);
    }

    public function test_fingerprint_is_stable_and_changes_with_source_facts(): void
    {
        $facts = ['location_id' => 5, 'category' => 'restaurant', 'reviews_30d' => 12];
        $reordered = ['reviews_30d' => 12, 'category' => 'restaurant', 'location_id' => 5];

        $this->assertSame(
            ReviewAskPolicyContract::fingerprint($facts),
            ReviewAskPolicyContract::fingerprint($reordered),
            'identical source facts must not trigger a second generation',
        );

        $this->assertNotSame(
            ReviewAskPolicyContract::fingerprint($facts),
            ReviewAskPolicyContract::fingerprint(['location_id' => 5, 'category' => 'restaurant', 'reviews_30d' => 30]),
        );
    }
}
