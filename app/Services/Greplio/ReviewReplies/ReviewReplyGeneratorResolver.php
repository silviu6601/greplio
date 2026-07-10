<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;

class ReviewReplyGeneratorResolver
{
    public function __construct(
        private RuleBasedReviewReplyGenerator $ruleBasedReviewReplyGenerator,
        private OpenAiReviewReplyGenerator $openAiReviewReplyGenerator,
    ) {}

    public function resolve(?string $providerOverride = null, bool $forceAi = false, bool $forceRuleBased = false, ?string $modelOverride = null): ReviewReplyGeneratorInterface
    {
        if ($forceRuleBased) {
            return $this->ruleBasedReviewReplyGenerator;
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
}
