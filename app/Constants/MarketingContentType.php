<?php

namespace App\Constants;

enum MarketingContentType: string
{
    case EDUCATIONAL = 'educational';
    case PAIN_POINT = 'pain_point';
    case FEATURE_SPOTLIGHT = 'feature_spotlight';
    case ILLUSTRATIVE_SCENARIO = 'illustrative_scenario';
    case MANAGEMENT_TIP = 'management_tip';
    case REPUTATION_INSIGHT = 'reputation_insight';
    case MULTI_LOCATION_INSIGHT = 'multi_location_insight';
    case PRODUCT_BENEFIT = 'product_benefit';
    case GOOGLE_PROFILE_TIP = 'google_profile_tip';
    case REVIEW_MANAGEMENT_TIP = 'review_management_tip';
    case BLOG_PROMOTION = 'blog_promotion';
    case QUESTION_ENGAGEMENT = 'question_engagement';

    public function label(): string
    {
        return match ($this) {
            self::EDUCATIONAL => 'Educational',
            self::PAIN_POINT => 'Pain point',
            self::FEATURE_SPOTLIGHT => 'Feature spotlight',
            self::ILLUSTRATIVE_SCENARIO => 'Illustrative scenario',
            self::MANAGEMENT_TIP => 'Management tip',
            self::REPUTATION_INSIGHT => 'Reputation insight',
            self::MULTI_LOCATION_INSIGHT => 'Multi-location insight',
            self::PRODUCT_BENEFIT => 'Product benefit',
            self::GOOGLE_PROFILE_TIP => 'Google profile tip',
            self::REVIEW_MANAGEMENT_TIP => 'Review-management tip',
            self::BLOG_PROMOTION => 'Blog promotion',
            self::QUESTION_ENGAGEMENT => 'Question / engagement',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
