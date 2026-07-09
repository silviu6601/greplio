<?php

namespace App\Constants;

class GoogleReviewReportCategory
{
    public const LOW_QUALITY_INFORMATION = 'low_quality_information';

    public const PROFANITY = 'profanity';

    public const HARMFUL = 'harmful';

    public const BULLYING_OR_HARASSMENT = 'bullying_or_harassment';

    public const DISCRIMINATION_OR_HATE_SPEECH = 'discrimination_or_hate_speech';

    public const PERSONAL_INFORMATION = 'personal_information';

    public const NOT_HELPFUL = 'not_helpful';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::LOW_QUALITY_INFORMATION => __('Low quality information'),
            self::PROFANITY => __('Profanity'),
            self::HARMFUL => __('Harmful'),
            self::BULLYING_OR_HARASSMENT => __('Bullying or harassment'),
            self::DISCRIMINATION_OR_HATE_SPEECH => __('Discrimination or hate speech'),
            self::PERSONAL_INFORMATION => __('Personal information'),
            self::NOT_HELPFUL => __('Not helpful'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function descriptions(): array
    {
        return [
            self::LOW_QUALITY_INFORMATION => __('Review is off-topic, contains ads, or is gibberish or repetitive.'),
            self::PROFANITY => __('Review contains swear words, or has pornographic or sexually explicit language.'),
            self::HARMFUL => __('Review contains content that encourages, promotes or provides instructions for self-harm, misuse of dangerous items or substances, or details or encourages graphic violence to people or animals.'),
            self::BULLYING_OR_HARASSMENT => __('Review personally attacks a specific individual.'),
            self::DISCRIMINATION_OR_HATE_SPEECH => __('Review has harmful language about an individual or group based on identity.'),
            self::PERSONAL_INFORMATION => __('Review contains personal information, such as an address or phone number.'),
            self::NOT_HELPFUL => __('Review doesn\'t help people decide whether to go to this place.'),
        ];
    }

    public static function label(?string $category): string
    {
        $category = self::validValue($category);

        return $category === null
            ? __('No matching Google report category')
            : self::options()[$category];
    }

    public static function description(?string $category): string
    {
        $category = self::validValue($category);

        return $category === null
            ? __('No matching Google report category yet.')
            : self::descriptions()[$category];
    }

    public static function validValue(mixed $category): ?string
    {
        if (! is_scalar($category) || blank((string) $category)) {
            return null;
        }

        $category = (string) $category;

        return array_key_exists($category, self::options()) ? $category : null;
    }

    public static function isValid(mixed $category): bool
    {
        return self::validValue($category) !== null;
    }
}
