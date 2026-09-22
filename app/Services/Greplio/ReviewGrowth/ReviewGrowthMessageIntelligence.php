<?php

namespace App\Services\Greplio\ReviewGrowth;

use App\Constants\ReviewRequestChannel;
use App\Models\Location;
use App\Services\Greplio\ReviewRequestComplianceValidator;
use App\Services\Greplio\ReviewRequestDefaultTemplateService;

/**
 * Step 32C — message intelligence (shadow).
 *
 * The Step 32B message editor is not redesigned. Greplio first checks whether
 * the approved default template is already strong enough, and only keeps an
 * AI-proposed alternative when it passes the production compliance validator.
 * Nothing is published here.
 */
class ReviewGrowthMessageIntelligence
{
    public function __construct(
        private readonly ReviewRequestDefaultTemplateService $templates,
        private readonly ReviewRequestComplianceValidator $compliance,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function assess(
        Location $location,
        string $channel,
        bool $existingDefaultAdequate,
        ?string $proposedMessage,
        ?string $why = null,
    ): array {
        $channel = in_array($channel, [ReviewRequestChannel::EMAIL, ReviewRequestChannel::SMS], true)
            ? $channel
            : ReviewRequestChannel::EMAIL;

        $default = $this->templates->defaultFor($location->tenant, $channel, (int) $location->id);
        $defaultResult = $this->compliance->validateTemplate(
            $default['body'],
            $channel === ReviewRequestChannel::EMAIL ? $default['subject'] : null,
            null,
            $channel,
        );

        $proposedResult = null;

        if ($proposedMessage !== null) {
            $proposedResult = $this->compliance->validateTemplate(
                $proposedMessage,
                $channel === ReviewRequestChannel::EMAIL ? (string) ($default['subject'] ?? '') : null,
                null,
                $channel,
            );
        }

        $keepProposal = $proposedMessage !== null
            && $proposedResult !== null
            && $proposedResult['valid'] === true
            && $existingDefaultAdequate === false;

        return [
            'channel' => $channel,
            'default_template_id' => $default['template_id'],
            'default_template_name' => $default['name'],
            'default_body' => $default['body'],
            'default_compliant' => (bool) $defaultResult['valid'],
            'default_compliance_errors' => array_values((array) $defaultResult['errors']),
            'existing_default_adequate' => $existingDefaultAdequate,
            'proposed_message' => $keepProposal ? $proposedMessage : null,
            'proposed_message_compliant' => $proposedResult === null ? null : (bool) $proposedResult['valid'],
            'proposed_message_errors' => $proposedResult === null ? [] : array_values((array) $proposedResult['errors']),
            'why' => $why,
            'applied' => false,
            'note' => __('Shadow only: Greplio never publishes a message change from this analysis.'),
        ];
    }
}
