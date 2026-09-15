<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

/**
 * Step 25A — the review classification the relationship policy is built on.
 *
 * The cases mirror the classification the reply prompt already asks the model
 * to decide before writing, so the benchmark and the production generator keep
 * the same vocabulary.
 */
enum ReviewReplyReviewType: string
{
    case RatingOnly = 'rating_only';
    case ShortPositive = 'short_positive';
    case DetailedPositive = 'detailed_positive';
    case Mixed = 'mixed';
    case Negative = 'negative';
    case SensitiveOrThirdParty = 'sensitive_or_third_party';

    public function isPositive(): bool
    {
        return match ($this) {
            self::ShortPositive, self::DetailedPositive => true,
            default => false,
        };
    }

    public function isUnhappyCustomer(): bool
    {
        return match ($this) {
            self::Mixed, self::Negative, self::SensitiveOrThirdParty => true,
            default => false,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $type): string => $type->value, self::cases());
    }
}
