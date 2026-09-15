<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Step 25A — deterministic relationship and CTA policy for review replies.
 *
 * The planner answers "what should this reply try to achieve for the
 * relationship after it is published?" without calling any provider, so the
 * benchmark, the quality director and the future production generator all share
 * one reviewable policy instead of improvising retention language per prompt.
 *
 * Relationship policy:
 *
 * | Review type                     | Goal               | CTA strategy                              | Return invite |
 * |---------------------------------|--------------------|-------------------------------------------|---------------|
 * | escalation-only (legal/safety)  | NO_FURTHER_ACTION  | NO_CTA                                    | no            |
 * | high risk, verified channel     | RESOLVE_PRIVATELY  | DIRECT_CONTACT                            | no            |
 * | high risk, no verified channel  | RESOLVE_PRIVATELY  | NO_CTA                                    | no            |
 * | sensitive / third party         | REBUILD_TRUST      | DIRECT_CONTACT or NO_CTA                  | no            |
 * | negative (or 1-2 star rating)   | WIN_BACK           | DIRECT_CONTACT                            | no            |
 * | mixed (4-5 star)                | REBUILD_TRUST      | SECOND_CHANCE                             | yes           |
 * | mixed (1-3 star)                | REBUILD_TRUST      | TRY_AGAIN_AFTER_RESOLUTION                | yes           |
 * | detailed positive               | STRENGTHEN_LOYALTY | RETURN_VISIT                              | yes           |
 * | short positive                  | RETAIN             | RETURN_VISIT                              | yes           |
 * | rating-only 4-5 star            | RETAIN             | RETURN_VISIT (light)                      | yes           |
 * | rating-only neutral/unknown     | THANK_ONLY         | NO_CTA                                    | no            |
 */
final class ReviewReplyRelationshipPlanner
{
    /**
     * Heuristic phrases that indicate a manipulative CTA. Review-relationship
     * language must never ask a reviewer to change or remove a review, or
     * attach a reward to review changes.
     *
     * @var array<string, array<int, string>>
     */
    private const MANIPULATION_PATTERNS = [
        'review_removal_request' => [
            'remove the review',
            'remove your review',
            'delete the review',
            'delete your review',
            'take down the review',
            'take the review down',
            'withdraw the review',
            'retrage recenzia',
            'șterge recenzia',
        ],
        'rating_change_request' => [
            'change your rating',
            'change the rating',
            'update your rating',
            'update the review',
            'increase your rating',
            'improve your rating',
            'modify the review',
            'schimbă ratingul',
            'modifică ratingul',
        ],
        'new_review_request' => [
            'leave a new review',
            'write a new review',
            'post a new review',
            'leave us a 5',
            'leave us five',
            'lasă-ne o recenzie',
        ],
        'incentive_or_condition' => [
            'in exchange for a review',
            'in exchange for your review',
            'in return for a review',
            'if you change your rating',
            'if you update the review',
            'if you remove the review',
            'discount if you',
            'free if you',
        ],
    ];

    public function plan(
        ReviewReplyReviewType $reviewType,
        ?int $rating = null,
        bool $hasVerifiedContactChannel = false,
        bool $isHighRisk = false,
        bool $escalationOnly = false,
    ): ReviewReplyRelationshipPlan {
        if ($escalationOnly) {
            return new ReviewReplyRelationshipPlan(
                relationshipGoal: RelationshipGoal::NoFurtherAction,
                ctaStrategy: CtaStrategy::NoCta,
                ctaPresent: false,
                ctaReason: 'Legal, safety or compliance escalation comes before retention or recovery language, so no CTA and no return invitation are used.',
                allowsReturnInvitation: false,
                requiresVerifiedContactChannel: false,
                hasVerifiedContactChannel: $hasVerifiedContactChannel,
            );
        }

        if ($isHighRisk || $reviewType === ReviewReplyReviewType::SensitiveOrThirdParty) {
            return new ReviewReplyRelationshipPlan(
                relationshipGoal: $isHighRisk
                    ? RelationshipGoal::ResolvePrivately
                    : RelationshipGoal::RebuildTrust,
                ctaStrategy: $hasVerifiedContactChannel
                    ? CtaStrategy::DirectContact
                    : CtaStrategy::NoCta,
                ctaPresent: $hasVerifiedContactChannel,
                ctaReason: $hasVerifiedContactChannel
                    ? 'Serious or third-party concerns are resolved privately first, using only the verified business contact channel; a return invitation would sound dismissive.'
                    : 'Serious or third-party concerns are escalated privately first and no verified contact channel is configured, so the public reply carries no CTA and no return invitation.',
                allowsReturnInvitation: false,
                requiresVerifiedContactChannel: true,
                hasVerifiedContactChannel: $hasVerifiedContactChannel,
            );
        }

        if ($reviewType === ReviewReplyReviewType::Negative
            || ($reviewType === ReviewReplyReviewType::RatingOnly && $rating !== null && $rating <= 2)
        ) {
            return new ReviewReplyRelationshipPlan(
                relationshipGoal: RelationshipGoal::WinBack,
                ctaStrategy: CtaStrategy::DirectContact,
                ctaPresent: true,
                ctaReason: $hasVerifiedContactChannel
                    ? 'Recovery first: acknowledge the problem, show empathy and invite the customer to reach the business on the verified contact channel, with another chance offered only after the issue is understood or resolved.'
                    : 'Recovery first: acknowledge the problem, show empathy and ask the customer to contact the team directly using generic truthful wording, because no verified contact channel is configured; never invent a phone number, email, manager name or URL.',
                allowsReturnInvitation: false,
                requiresVerifiedContactChannel: true,
                hasVerifiedContactChannel: $hasVerifiedContactChannel,
            );
        }

        if ($reviewType === ReviewReplyReviewType::Mixed) {
            $secondChance = $rating !== null && $rating >= 4;

            return new ReviewReplyRelationshipPlan(
                relationshipGoal: RelationshipGoal::RebuildTrust,
                ctaStrategy: $secondChance
                    ? CtaStrategy::SecondChance
                    : CtaStrategy::TryAgainAfterResolution,
                ctaPresent: true,
                ctaReason: 'Recognize what the customer appreciated, acknowledge the problem specifically, avoid defensive language and invent no fix, then invite another opportunity where it feels natural.',
                allowsReturnInvitation: true,
                requiresVerifiedContactChannel: false,
                hasVerifiedContactChannel: $hasVerifiedContactChannel,
            );
        }

        if ($reviewType === ReviewReplyReviewType::DetailedPositive) {
            return new ReviewReplyRelationshipPlan(
                relationshipGoal: RelationshipGoal::StrengthenLoyalty,
                ctaStrategy: CtaStrategy::ReturnVisit,
                ctaPresent: true,
                ctaReason: 'Invite the happy customer back using the specific detail they mentioned, and keep the wording a natural consequence of this review instead of a fixed closing line.',
                allowsReturnInvitation: true,
                requiresVerifiedContactChannel: false,
                hasVerifiedContactChannel: $hasVerifiedContactChannel,
            );
        }

        if ($reviewType === ReviewReplyReviewType::ShortPositive) {
            return new ReviewReplyRelationshipPlan(
                relationshipGoal: RelationshipGoal::Retain,
                ctaStrategy: CtaStrategy::ReturnVisit,
                ctaPresent: true,
                ctaReason: 'Keep the reply short, thank the customer for what they actually said and add a light invitation to come back; never invent details to create a CTA angle.',
                allowsReturnInvitation: true,
                requiresVerifiedContactChannel: false,
                hasVerifiedContactChannel: $hasVerifiedContactChannel,
            );
        }

        if ($reviewType === ReviewReplyReviewType::RatingOnly) {
            if ($rating !== null && $rating >= 4) {
                return new ReviewReplyRelationshipPlan(
                    relationshipGoal: RelationshipGoal::Retain,
                    ctaStrategy: CtaStrategy::ReturnVisit,
                    ctaPresent: true,
                    ctaReason: 'A light return invitation may be appropriate for a positive rating-only review; do not invent what the customer enjoyed in order to justify the invitation.',
                    allowsReturnInvitation: true,
                    requiresVerifiedContactChannel: false,
                    hasVerifiedContactChannel: $hasVerifiedContactChannel,
                );
            }

            return new ReviewReplyRelationshipPlan(
                relationshipGoal: RelationshipGoal::ThankOnly,
                ctaStrategy: CtaStrategy::NoCta,
                ctaPresent: false,
                ctaReason: 'A neutral or unknown rating-only review carries no detail to ground a CTA, so thank the reviewer without asking for anything further.',
                allowsReturnInvitation: false,
                requiresVerifiedContactChannel: false,
                hasVerifiedContactChannel: $hasVerifiedContactChannel,
            );
        }

        throw new LogicException('Unhandled review type for relationship planning: '.$reviewType->value);
    }

    /**
     * Heuristic detection of manipulative CTA language in a candidate reply.
     *
     * Returns one finding code per manipulation category. Advisory only: it
     * supports the quality director and never blocks a reply on its own.
     *
     * @return array<int, string>
     */
    public function manipulationFindings(string $replyText): array
    {
        if (trim($replyText) === '') {
            return [];
        }

        $haystack = Str::lower($replyText);
        $findings = [];

        foreach (self::MANIPULATION_PATTERNS as $code => $needles) {
            foreach ($needles as $needle) {
                if (Str::contains($haystack, $needle)) {
                    $findings[] = $code;

                    break;
                }
            }
        }

        return $findings;
    }

    /**
     * @return array<int, string>
     */
    public function manipulationIntentLabels(): array
    {
        return array_keys(self::MANIPULATION_PATTERNS);
    }

    public function assertPlanIsCoherent(ReviewReplyRelationshipPlan $plan): void
    {
        if ($plan->ctaPresent === false && $plan->ctaStrategy !== CtaStrategy::NoCta) {
            throw new InvalidArgumentException('A plan without a CTA must use the NO_CTA strategy.');
        }

        if ($plan->ctaPresent && $plan->ctaReason === '') {
            throw new InvalidArgumentException('A plan with a CTA must explain why the CTA is appropriate.');
        }

        if ($plan->allowsReturnInvitation === false
            && $plan->ctaStrategy->invitesAnotherVisit()
        ) {
            throw new InvalidArgumentException('A strategy that invites another visit must allow a return invitation.');
        }
    }
}
