<?php

namespace App\Services\Greplio;

use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestTemplateStatus;
use App\Models\ReviewRequestTemplate;
use App\Models\Tenant;

class ReviewRequestDefaultTemplateService
{
    public function ensureForTenant(Tenant $tenant): void
    {
        $existingTemplates = $tenant->reviewRequestTemplates()->get();
        $hasCustomizedTemplates = $existingTemplates->contains(fn (ReviewRequestTemplate $template): bool => data_get($template->metadata, 'source') !== 'default_review_request_templates');

        if ($hasCustomizedTemplates) {
            return;
        }

        foreach ($this->templates() as $template) {
            ReviewRequestTemplate::query()->updateOrCreate([
                'tenant_id' => $tenant->id,
                'location_id' => null,
                'name' => $template['name'],
                'channel' => $template['channel'],
            ], [
                'subject' => $template['subject'],
                'body' => $template['body'],
                'status' => ReviewRequestTemplateStatus::ACTIVE,
                'is_default' => $template['is_default'],
                'compliance_notes' => 'Safe default template created by Greplio.',
                'metadata' => [
                    'source' => 'default_review_request_templates',
                    'template_key' => $template['key'],
                ],
            ]);
        }
    }

    /**
     * @return array<int, array{key: string, name: string, channel: string, subject: ?string, body: string, is_default: bool}>
     */
    public function templates(): array
    {
        return [
            [
                'key' => 'default_email',
                'name' => 'Default Email Review Request',
                'channel' => ReviewRequestChannel::EMAIL,
                'subject' => 'How was your experience at {{Location Name}}?',
                'body' => "Hi {{First Name}},\n\nThank you for visiting {{Location Name}}. We’d appreciate your honest feedback about your experience.\n\n{{Review Link}}\n\nBest regards,\n{{Location Name}} Team\n\nYou are receiving this because you agreed to receive feedback requests. You can opt out here: {{Opt Out Link}}",
                'is_default' => true,
            ],
            [
                'key' => 'default_sms',
                'name' => 'Default SMS Review Request',
                'channel' => ReviewRequestChannel::SMS,
                'subject' => null,
                'body' => 'Hi {{First Name}}, thank you for visiting {{Location Name}}. We’d appreciate your honest feedback: {{Review Link}} Reply STOP to opt out.',
                'is_default' => true,
            ],
            [
                'key' => 'healthcare_email',
                'name' => 'Healthcare-safe Email Review Request',
                'channel' => ReviewRequestChannel::EMAIL,
                'subject' => 'Feedback for {{Location Name}}',
                'body' => "Hi {{First Name}},\n\nThank you for visiting {{Location Name}}. We’d appreciate your honest feedback about your experience.\n\n{{Review Link}}\n\nBest regards,\n{{Location Name}} Team\n\nYou are receiving this because you agreed to receive feedback requests. You can opt out here: {{Opt Out Link}}",
                'is_default' => false,
            ],
            [
                'key' => 'healthcare_sms',
                'name' => 'Healthcare-safe SMS Review Request',
                'channel' => ReviewRequestChannel::SMS,
                'subject' => null,
                'body' => 'Hi {{First Name}}, thank you for visiting {{Location Name}}. We’d appreciate your honest feedback about your experience: {{Review Link}} Reply STOP to opt out.',
                'is_default' => false,
            ],
            [
                'key' => 'legal_email',
                'name' => 'Legal-safe Email Review Request',
                'channel' => ReviewRequestChannel::EMAIL,
                'subject' => 'Feedback for {{Location Name}}',
                'body' => "Hi {{First Name}},\n\nThank you for contacting {{Location Name}}. We’d appreciate your honest feedback about your experience.\n\n{{Review Link}}\n\nBest regards,\n{{Location Name}} Team\n\nYou are receiving this because you agreed to receive feedback requests. You can opt out here: {{Opt Out Link}}",
                'is_default' => false,
            ],
            [
                'key' => 'legal_sms',
                'name' => 'Legal-safe SMS Review Request',
                'channel' => ReviewRequestChannel::SMS,
                'subject' => null,
                'body' => 'Hi {{First Name}}, thank you for contacting {{Location Name}}. We’d appreciate your honest feedback about your experience: {{Review Link}} Reply STOP to opt out.',
                'is_default' => false,
            ],
        ];
    }
}
