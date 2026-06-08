<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestChannel;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\ReviewRequestComplianceValidator;
use App\Services\Greplio\ReviewRequestTemplateRenderer;

class ReviewRequestComplianceTest extends FeatureTest
{
    public function test_unsafe_review_request_language_is_rejected(): void
    {
        $validator = app(ReviewRequestComplianceValidator::class);

        foreach ([
            'Please leave us a 5-star review: {{Review Link}}',
            'Please leave us a positive review: {{Review Link}}',
            'Happy customers can review us here: {{Review Link}}',
            'We will give you a gift for a review: {{Review Link}}',
            'Write a fake review here: {{Review Link}}',
        ] as $body) {
            $result = $validator->validateTemplate($body, null, null, ReviewRequestChannel::EMAIL);

            $this->assertFalse($result['valid']);
            $this->assertNotEmpty($result['errors']);
        }
    }

    public function test_honest_feedback_language_is_accepted_and_footers_are_appended(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Bright Harbor',
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::SMS,
            'message_body' => 'Thank you for visiting {{Location Name}}. We’d appreciate your honest feedback: {{Review Link}}.',
            'review_url' => 'https://reviews.example.test/bright-harbor',
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'location_id' => $location->id,
            'first_name' => 'Ana',
        ]);

        $result = app(ReviewRequestComplianceValidator::class)->validateTemplate($campaign->message_body, null, null, ReviewRequestChannel::SMS);
        $rendered = app(ReviewRequestTemplateRenderer::class)->render($campaign, $recipient);

        $this->assertTrue($result['valid']);
        $this->assertStringContainsString('https://reviews.example.test/bright-harbor', $rendered['body']);
        $this->assertStringContainsString('Reply STOP to opt out.', $rendered['body']);
    }

    public function test_healthcare_or_legal_sensitive_terms_are_rejected(): void
    {
        $result = app(ReviewRequestComplianceValidator::class)->validateTemplate(
            'Thank you for your patient appointment. Review us: {{Review Link}}',
            null,
            'healthcare',
            ReviewRequestChannel::EMAIL,
        );

        $this->assertFalse($result['valid']);
        $this->assertNotEmpty($result['warnings']);
    }
}
