<?php

namespace App\Constants;

class ReviewReportabilityCategory
{
    public const FAKE_ENGAGEMENT_OR_SPAM = 'fake_engagement_or_spam';

    public const RATING_MANIPULATION = 'rating_manipulation';

    public const INCENTIVIZED_OR_BIASED_REVIEWS = 'incentivized_or_biased_reviews';

    public const CONFLICT_OF_INTEREST = 'conflict_of_interest';

    public const OFF_TOPIC = 'off_topic';

    public const PROFANITY_OR_OFFENSIVE_CONTENT = 'profanity_or_offensive_content';

    public const HARASSMENT_OR_BULLYING = 'harassment_or_bullying';

    public const HATE_OR_DISCRIMINATORY_CONTENT = 'hate_or_discriminatory_content';

    public const PERSONAL_INFORMATION_OR_PRIVACY = 'personal_information_or_privacy';

    public const SEXUALLY_EXPLICIT_CONTENT = 'sexually_explicit_content';

    public const DANGEROUS_OR_ILLEGAL_CONTENT = 'dangerous_or_illegal_content';

    public const REGULATED_OR_RESTRICTED_CONTENT = 'regulated_or_restricted_content';

    public const IMPERSONATION_OR_MISREPRESENTATION = 'impersonation_or_misrepresentation';

    public const MISINFORMATION = 'misinformation';

    public const LEGAL_OR_DEFAMATION_REVIEW_NEEDED = 'legal_or_defamation_review_needed';

    public const NOT_REPORTABLE_NEGATIVE_EXPERIENCE = 'not_reportable_negative_experience';

    public const NOT_HELPFUL = 'not_helpful';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::FAKE_ENGAGEMENT_OR_SPAM => __('Fake engagement or spam'),
            self::RATING_MANIPULATION => __('Rating manipulation'),
            self::INCENTIVIZED_OR_BIASED_REVIEWS => __('Incentivized or biased reviews'),
            self::CONFLICT_OF_INTEREST => __('Conflict of interest'),
            self::OFF_TOPIC => __('Off topic'),
            self::PROFANITY_OR_OFFENSIVE_CONTENT => __('Profanity or offensive content'),
            self::HARASSMENT_OR_BULLYING => __('Harassment or bullying'),
            self::HATE_OR_DISCRIMINATORY_CONTENT => __('Hate or discriminatory content'),
            self::PERSONAL_INFORMATION_OR_PRIVACY => __('Personal information or privacy'),
            self::SEXUALLY_EXPLICIT_CONTENT => __('Sexually explicit content'),
            self::DANGEROUS_OR_ILLEGAL_CONTENT => __('Dangerous or illegal content'),
            self::REGULATED_OR_RESTRICTED_CONTENT => __('Regulated or restricted content'),
            self::IMPERSONATION_OR_MISREPRESENTATION => __('Impersonation or misrepresentation'),
            self::MISINFORMATION => __('Misinformation'),
            self::LEGAL_OR_DEFAMATION_REVIEW_NEEDED => __('Legal or defamation review needed'),
            self::NOT_REPORTABLE_NEGATIVE_EXPERIENCE => __('Not reportable negative experience'),
            self::NOT_HELPFUL => __('Not helpful'),
        ];
    }
}
