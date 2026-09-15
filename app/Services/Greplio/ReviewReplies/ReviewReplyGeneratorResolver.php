<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;

class ReviewReplyGeneratorResolver
{
    public const ENGINE_INTELLIGENCE = 'intelligence';

    public const ENGINE_LEGACY = 'legacy';

    public function __construct(
        private RuleBasedReviewReplyGenerator $ruleBasedReviewReplyGenerator,
        private OpenAiReviewReplyGenerator $openAiReviewReplyGenerator,
        private ReviewReplyIntelligenceGenerator $reviewReplyIntelligenceGenerator,
    ) {}

    /**
     * Configured production engine: GREPLIO_REVIEW_REPLY_ENGINE=intelligence runs
     * the approved vNext engine; anything else keeps the legacy OpenAI generator
     * as the staging/rollback path.
     */
    public function engine(): string
    {
        $engine = strtolower(trim((string) config('services.greplio.review_reply_engine', self::ENGINE_LEGACY)));

        return $engine === self::ENGINE_INTELLIGENCE ? self::ENGINE_INTELLIGENCE : self::ENGINE_LEGACY;
    }

    public function intelligenceEnabled(): bool
    {
        return $this->engine() === self::ENGINE_INTELLIGENCE;
    }

    public function resolve(?string $providerOverride = null, bool $forceAi = false, bool $forceRuleBased = false, ?string $modelOverride = null): ReviewReplyGeneratorInterface
    {
        if ($forceRuleBased) {
            return $this->ruleBasedReviewReplyGenerator;
        }

        if ($this->intelligenceEnabled() && $this->reviewReplyIntelligenceGenerator->isConfigured()) {
            return $this->reviewReplyIntelligenceGenerator;
        }

        $provider = $providerOverride ?: (string) config('services.greplio.reply_draft_provider', 'rule_based');
        $aiEnabled = (bool) config('services.greplio.ai_reply_drafts_enabled', false);

        if ($forceAi) {
            $provider = 'openai';
            $aiEnabled = true;
        }

        if (
            $provider === 'openai'
            && ($aiEnabled || $providerOverride === 'openai')
            && $this->openAiReviewReplyGenerator->isConfigured($modelOverride)
        ) {
            return $this->openAiReviewReplyGenerator;
        }

        return $this->ruleBasedReviewReplyGenerator;
    }

    public function fallback(): RuleBasedReviewReplyGenerator
    {
        return $this->ruleBasedReviewReplyGenerator;
    }

    public function openAiConfigured(?string $modelOverride = null): bool
    {
        return $this->openAiReviewReplyGenerator->isConfigured($modelOverride);
    }

    /**
     * True when the configured production engine has a usable provider. Used by
     * the async preparation path to decide whether a queued draft run can
     * produce anything better than the safe rule-based draft.
     */
    public function engineConfigured(): bool
    {
        return $this->intelligenceEnabled()
            ? $this->reviewReplyIntelligenceGenerator->isConfigured()
            : $this->openAiReviewReplyGenerator->isConfigured();
    }

    public function intelligenceGenerator(): ReviewReplyIntelligenceGenerator
    {
        return $this->reviewReplyIntelligenceGenerator;
    }
}
