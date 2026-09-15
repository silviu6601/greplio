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

    public const SAFE_VISUAL_FOCUS = 'safe_visual_focus';

    public const SAFE_PHOTO_BRIEF = 'safe_photo_brief';

    public const SANITIZED_VISUAL_MEANING = 'sanitized_visual_meaning';

    public const POST_THEME = 'post_theme';

    public const PRIMARY_POST_THEME = 'primary_post_theme';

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
            self::SAFE_VISUAL_FOCUS,
            self::SAFE_PHOTO_BRIEF,
            self::SANITIZED_VISUAL_MEANING,
            self::POST_THEME,
            self::PRIMARY_POST_THEME,
        ];
    }
}
