<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

/**
 * Step 25A — the call to action strategy used by a review reply.
 *
 * A CTA is strongly preferred when it feels natural and useful, but it is not
 * mechanically mandatory. The strategy is internal metadata: the published
 * reply stays natural prose.
 */
enum CtaStrategy: string
{
    case ReturnVisit = 'RETURN_VISIT';
    case SecondChance = 'SECOND_CHANCE';
    case DirectContact = 'DIRECT_CONTACT';
    case TryAgainAfterResolution = 'TRY_AGAIN_AFTER_RESOLUTION';
    case ContinueRelationship = 'CONTINUE_RELATIONSHIP';
    case NoCta = 'NO_CTA';

    public function label(): string
    {
        return match ($this) {
            self::ReturnVisit => 'invite the customer back',
            self::SecondChance => 'invite another opportunity',
            self::DirectContact => 'move the conversation to a direct, verified contact path',
            self::TryAgainAfterResolution => 'invite another visit once the issue is understood or resolved',
            self::ContinueRelationship => 'continue an existing relationship naturally',
            self::NoCta => 'no call to action',
        };
    }

    public function invitesAnotherVisit(): bool
    {
        return match ($this) {
            self::ReturnVisit, self::SecondChance, self::TryAgainAfterResolution, self::ContinueRelationship => true,
            self::DirectContact, self::NoCta => false,
        };
    }

    public function isRecoveryOriented(): bool
    {
        return match ($this) {
            self::SecondChance, self::DirectContact, self::TryAgainAfterResolution => true,
            default => false,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $strategy): string => $strategy->value, self::cases());
    }
}
