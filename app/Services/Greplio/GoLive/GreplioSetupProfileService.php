<?php

namespace App\Services\Greplio\GoLive;

use App\Constants\GreplioActionType;
use App\Constants\GreplioAutonomyMode;
use App\Constants\GreplioSetupProfile;
use App\Constants\GreplioTrustActorType;
use App\Constants\GreplioTrustEventType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Autonomy\GreplioAutonomyPolicyService;
use App\Services\Greplio\Autonomy\GreplioTrustRecordService;

/**
 * Step 12A — activation profiles.
 *
 * Profiles PROPOSE settings; AUTOPILOT never silently enables external
 * auto-execution — explicit confirmation is required (Step 10A) and feature
 * gates remain authoritative.
 */
class GreplioSetupProfileService
{
    public function __construct(
        private readonly GreplioAutonomyPolicyService $policies,
        private readonly GreplioTrustRecordService $trust,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function propose(string $profile): array
    {
        $external = GreplioAutonomyMode::APPROVAL_REQUIRED;
        if ($profile === GreplioSetupProfile::AUTOPILOT) {
            $external = GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS;
        }

        return [
            'profile' => $profile,
            'proposed' => [
                GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND => $external,
                GreplioActionType::GOOGLE_POST_PUBLICATION => $external,
                GreplioActionType::REVIEW_REPLY_PUBLICATION => GreplioAutonomyMode::APPROVAL_REQUIRED,
                GreplioActionType::GBP_PROFILE_MUTATION => GreplioAutonomyMode::MANUAL_ONLY,
            ],
            'requires_external_autonomy_confirmation' => $external === GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(
        Tenant $tenant,
        User $actor,
        string $profile,
        bool $confirmedExternalAutonomy = false,
        ?int $defaultOperationsOwnerUserId = null,
    ): array {
        $proposal = $this->propose($profile);
        $wantsAutopilot = $proposal['requires_external_autonomy_confirmation'];

        if ($wantsAutopilot && ! $confirmedExternalAutonomy) {
            return [
                'applied' => false,
                'reason' => 'External autonomy requires explicit confirmation. No external auto-execution was enabled.',
                'proposal' => $proposal,
            ];
        }

        $effectiveSend = $wantsAutopilot && $confirmedExternalAutonomy
            ? GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS
            : GreplioAutonomyMode::APPROVAL_REQUIRED;
        $effectivePost = $wantsAutopilot && $confirmedExternalAutonomy
            ? GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS
            : GreplioAutonomyMode::APPROVAL_REQUIRED;

        $this->policies->setPolicy($tenant, $actor, [
            'action_type' => GreplioActionType::REVIEW_GROWTH_CAMPAIGN_SEND,
            'mode' => $effectiveSend,
            'limits' => ['daily_limit' => 200, 'weekly_limit' => 1000],
        ]);
        $this->policies->setPolicy($tenant, $actor, [
            'action_type' => GreplioActionType::GOOGLE_POST_PUBLICATION,
            'mode' => $effectivePost,
            'limits' => ['weekly_limit' => 7],
        ]);

        $data = ['setup_profile' => $profile];
        if ($defaultOperationsOwnerUserId !== null) {
            $data['operations_default_owner_user_id'] = $defaultOperationsOwnerUserId;
        }
        $tenant->update($data);

        $this->trust->record(
            $tenant,
            'internal_analysis',
            GreplioTrustEventType::POLICY_CHANGED,
            null,
            'go_live',
            'tenant',
            (int) $tenant->id,
            null,
            $actor,
            GreplioTrustActorType::USER,
            null,
            sprintf('Setup profile "%s" applied.', $profile),
            null,
            null,
            null,
            ['profile' => $profile, 'external_autonomy_enabled' => $effectiveSend === GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS],
        );

        return [
            'applied' => true,
            'profile' => $profile,
            'external_autonomy_enabled' => $effectiveSend === GreplioAutonomyMode::AUTO_EXECUTE_WITH_LIMITS,
        ];
    }
}
