<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

/**
 * Step 25A — the relationship outcome a review reply should aim for.
 *
 * This is internal structured reasoning metadata for the Review Reply
 * Intelligence benchmark and for the future production architecture. It is
 * never customer-facing text.
 */
enum RelationshipGoal: string
{
    case StrengthenLoyalty = 'STRENGTHEN_LOYALTY';
    case Retain = 'RETAIN';
    case WinBack = 'WIN_BACK';
    case RebuildTrust = 'REBUILD_TRUST';
    case ResolvePrivately = 'RESOLVE_PRIVATELY';
    case ThankOnly = 'THANK_ONLY';
    case NoFurtherAction = 'NO_FURTHER_ACTION';

    public function label(): string
    {
        return match ($this) {
            self::StrengthenLoyalty => 'strengthen loyalty with an already happy customer',
            self::Retain => 'keep this customer coming back',
            self::WinBack => 'recover a disappointed customer',
            self::RebuildTrust => 'rebuild trust after a mixed or damaged experience',
            self::ResolvePrivately => 'move resolution off the public thread',
            self::ThankOnly => 'thank the reviewer without asking for anything else',
            self::NoFurtherAction => 'take no further relationship action',
        };
    }

    public function isRecovery(): bool
    {
        return match ($this) {
            self::WinBack, self::RebuildTrust, self::ResolvePrivately => true,
            default => false,
        };
    }

    public function isRetention(): bool
    {
        return match ($this) {
            self::StrengthenLoyalty, self::Retain => true,
            default => false,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $goal): string => $goal->value, self::cases());
    }
}
