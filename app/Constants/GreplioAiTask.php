<?php

namespace App\Constants;

/**
 * Business AI tasks managers may request through GreplioAiRouter.
 *
 * Managers name a business task, never a provider. Provider/model selection
 * stays in configuration (services.greplio.ai_manager), so each task can be
 * routed independently later without touching domain code.
 */
class GreplioAiTask
{
    public const GOOGLE_POST_COPY = 'google_post_copy';

    public const REVIEW_REPLY = 'review_reply';

    /** Benchmark-only A/B judge task so the blind comparison can use an independent provider. */
    public const REVIEW_REPLY_BLIND_JUDGE = 'review_reply_blind_judge';

    public const MANAGER_REASONING = 'manager_reasoning';

    public const BUSINESS_ISSUE_ANALYSIS = 'business_issue_analysis';

    /** Step 26A — Customer Issue Intelligence (shadow) task. */
    public const CUSTOMER_ISSUE_INTELLIGENCE = 'customer_issue_intelligence';

    /** Step 26A — periodic Customer Recovery & Review Policy playbook extraction. */
    public const CUSTOMER_RECOVERY_PLAYBOOK = 'customer_recovery_playbook';

    /** Step 27A — Google Review Policy / reportability intelligence (shadow). */
    public const REPORTABILITY_INTELLIGENCE = 'reportability_intelligence';

    /** Step 28A — Google Profile Manager Intelligence (shadow). */
    public const GOOGLE_PROFILE_MANAGER = 'google_profile_manager';

    /** Step 29A — Content Ideas / content opportunity intelligence. */
    public const CONTENT_OPPORTUNITY = 'content_opportunity';

    /** Step 31A — Local Visibility Analyst (shadow vNext). */
    public const LOCAL_VISIBILITY_INTELLIGENCE = 'local_visibility_intelligence';

    /** Step 31C — Local Visibility Action Manager (shadow business decisions). */
    public const LOCAL_VISIBILITY_ACTION_MANAGER = 'local_visibility_action_manager';

    /** Step 32C — Review Growth Manager (shadow review-growth decisions). */
    public const REVIEW_GROWTH_MANAGER = 'review_growth_manager';

    /**
     * Step 40A.2C — the dedicated, tightly-scoped Review Ask Training task.
     * One job only: short practical staff coaching for inviting genuine
     * customers to leave an honest Google review at one location.
     */
    public const REVIEW_ASK_TRAINING = 'review_ask_training';

    /** Step 33A — Report Executive Intelligence (shadow executive summaries). */
    public const REPORT_EXECUTIVE_INTELLIGENCE = 'report_executive_intelligence';

    public const SAFE_VISUAL_FOCUS = 'safe_visual_focus';

    public const SAFE_PHOTO_BRIEF = 'safe_photo_brief';

    public const SANITIZED_VISUAL_MEANING = 'sanitized_visual_meaning';

    public const POST_THEME = 'post_theme';

    public const PRIMARY_POST_THEME = 'primary_post_theme';

    /**
     * Greplio corporate marketing task family.
     *
     * Unlike tenant tasks, these generate content that promotes Greplio
     * itself. They share the same router/providers and structured-output
     * contract; provider and model are resolved from
     * services.greplio.marketing.text.* instead of services.greplio.ai_manager.
     */
    public const MARKETING_SOCIAL = 'marketing_social';

    public const MARKETING_BLOG = 'marketing_blog';

    public const MARKETING_REWRITE = 'marketing_rewrite';

    public const MARKETING_TOPIC_GENERATION = 'marketing_topic_generation';

    public const MARKETING_CLAIM_VALIDATION = 'marketing_claim_validation';

    /**
     * @return array<int, string>
     */
    public static function marketing(): array
    {
        return [
            self::MARKETING_SOCIAL,
            self::MARKETING_BLOG,
            self::MARKETING_REWRITE,
            self::MARKETING_TOPIC_GENERATION,
            self::MARKETING_CLAIM_VALIDATION,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return [
            self::GOOGLE_POST_COPY,
            self::REVIEW_REPLY,
            self::REVIEW_REPLY_BLIND_JUDGE,
            self::MANAGER_REASONING,
            self::BUSINESS_ISSUE_ANALYSIS,
            self::CUSTOMER_ISSUE_INTELLIGENCE,
            self::CUSTOMER_RECOVERY_PLAYBOOK,
            self::REPORTABILITY_INTELLIGENCE,
            self::GOOGLE_PROFILE_MANAGER,
            self::CONTENT_OPPORTUNITY,
            self::LOCAL_VISIBILITY_INTELLIGENCE,
            self::LOCAL_VISIBILITY_ACTION_MANAGER,
            self::REVIEW_GROWTH_MANAGER,
            self::REVIEW_ASK_TRAINING,
            self::REPORT_EXECUTIVE_INTELLIGENCE,
            self::SAFE_VISUAL_FOCUS,
            self::SAFE_PHOTO_BRIEF,
            self::SANITIZED_VISUAL_MEANING,
            self::POST_THEME,
            self::PRIMARY_POST_THEME,
            ...self::marketing(),
        ];
    }
}
