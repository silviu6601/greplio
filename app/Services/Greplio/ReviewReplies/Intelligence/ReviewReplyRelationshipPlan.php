<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

/**
 * Step 25A — the internal relationship plan for one review reply.
 *
 * The four structured generator fields required by the benchmark map onto this
 * plan: relationship_goal, cta_strategy, cta_present and cta_reason.
 */
readonly class ReviewReplyRelationshipPlan
{
    public function __construct(
        public RelationshipGoal $relationshipGoal,
        public CtaStrategy $ctaStrategy,
        public bool $ctaPresent,
        public string $ctaReason,
        public bool $allowsReturnInvitation,
        public bool $requiresVerifiedContactChannel,
        public bool $hasVerifiedContactChannel,
    ) {}

    /**
     * The benchmark structured-output contract for this plan.
     *
     * @return array{
     *     relationship_goal: string,
     *     cta_strategy: string,
     *     cta_present: bool,
     *     cta_reason: string,
     *     allows_return_invitation: bool,
     *     requires_verified_contact_channel: bool,
     *     has_verified_contact_channel: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'relationship_goal' => $this->relationshipGoal->value,
            'cta_strategy' => $this->ctaStrategy->value,
            'cta_present' => $this->ctaPresent,
            'cta_reason' => $this->ctaReason,
            'allows_return_invitation' => $this->allowsReturnInvitation,
            'requires_verified_contact_channel' => $this->requiresVerifiedContactChannel,
            'has_verified_contact_channel' => $this->hasVerifiedContactChannel,
        ];
    }
}
