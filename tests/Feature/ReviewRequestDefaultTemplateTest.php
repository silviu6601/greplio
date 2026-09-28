<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestChannel;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\ReviewRequestComplianceValidator;
use App\Services\Greplio\ReviewRequestDefaultTemplateService;
use App\Services\Greplio\ReviewRequestTemplateRenderer;

class ReviewRequestDefaultTemplateTest extends FeatureTest
{
    public function test_default_email_template_includes_greeting_review_link_and_signoff(): void
    {
        $template = collect(app(ReviewRequestDefaultTemplateService::class)->templates())
            ->firstWhere('key', 'default_email');

        $this->assertSame('Default Email Review Request', $template['name']);
        $this->assertStringContainsString('Hi {{First Name}},', $template['body']);
        $this->assertStringContainsString("\n\n{{Review Link}}\n\n", $template['body']);
        $this->assertStringContainsString("Best regards,\n{{Location Name}} Team", $template['body']);
        /*
         * The email opt-out is delivered by the customer email layout (a real
         * unsubscribe link), not by a raw token in the template body — that
         * contract is covered by ReviewRequestGdprOptOutTest.
         */
        $this->assertStringNotContainsString('{{Opt Out Link}}', $template['body']);
        $this->assertTrue(app(ReviewRequestComplianceValidator::class)->validateTemplate($template['body'], $template['subject'], null, ReviewRequestChannel::EMAIL)['valid']);
    }

    public function test_default_sms_template_includes_first_name_review_link_and_stop_text(): void
    {
        $template = collect(app(ReviewRequestDefaultTemplateService::class)->templates())
            ->firstWhere('key', 'default_sms');

        $this->assertSame('Default SMS Review Request', $template['name']);
        $this->assertStringContainsString('{{First Name}}', $template['body']);
        $this->assertStringContainsString('{{Review Link}}', $template['body']);
        $this->assertStringContainsString('Reply STOP to opt out.', $template['body']);
        $this->assertTrue(app(ReviewRequestComplianceValidator::class)->validateTemplate($template['body'], null, null, ReviewRequestChannel::SMS)['valid']);
    }

    public function test_healthcare_and_legal_templates_are_cautious_and_include_visible_opt_out_text(): void
    {
        $templates = collect(app(ReviewRequestDefaultTemplateService::class)->templates())
            ->whereIn('key', ['healthcare_email', 'healthcare_sms', 'legal_email', 'legal_sms']);

        foreach ($templates as $template) {
            $this->assertStringContainsString('honest feedback', $template['body']);
            $this->assertStringNotContainsString('patient', mb_strtolower($template['body']));
            $this->assertStringNotContainsString('case', mb_strtolower($template['body']));
            $this->assertStringNotContainsString('5-star', mb_strtolower($template['body']));

            if ($template['channel'] === ReviewRequestChannel::SMS) {
                // SMS opt-out stays visible in the body; email opt-out is
                // rendered by the email layout instead.
                $this->assertStringContainsString('Reply STOP to opt out.', $template['body']);
            }
        }
    }

    public function test_renderer_supports_compact_tokens_and_missing_first_name_greeting(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Bright Harbor',
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'subject' => 'Feedback for {{LocationName}}',
            'message_body' => "Hi {{FirstName}},\n\n{{CompanyName}} appreciates your honest feedback: {{ReviewLink}}\n\nOpt out: {{OptOutLink}}",
            'review_url' => 'https://reviews.example.test/bright-harbor',
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'first_name' => null,
            'email_consent' => true,
        ]);

        $rendered = app(ReviewRequestTemplateRenderer::class)->render($campaign, $recipient, null, 'https://app.example.test/opt-out');

        $this->assertSame('Feedback for Bright Harbor', $rendered['subject']);
        $this->assertStringContainsString('Hi,', $rendered['body']);
        $this->assertStringNotContainsString('Hi ,', $rendered['body']);
        $this->assertStringContainsString($tenant->name, $rendered['body']);
        $this->assertStringContainsString('https://reviews.example.test/bright-harbor', $rendered['body']);
        $this->assertStringContainsString('https://app.example.test/opt-out', $rendered['body']);
    }

    public function test_rendered_output_does_not_duplicate_visible_opt_out_text(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::SMS,
            'message_body' => 'Hi {{First Name}}, feedback: {{Review Link}} Reply STOP to opt out.',
            'review_url' => 'https://reviews.example.test/location',
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'first_name' => 'Ana',
        ]);

        $rendered = app(ReviewRequestTemplateRenderer::class)->render($campaign, $recipient);

        $this->assertSame(1, substr_count($rendered['body'], 'Reply STOP to opt out.'));
    }
}
