<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Models\Review;
use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyContextBuilder;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyIntelligenceEngine;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyIntelligenceOutcome;
use Illuminate\Support\Str;

/**
 * Step 25C — the production review-reply generator that runs the approved
 * intelligence engine.
 *
 * It implements the existing ReviewReplyGeneratorInterface, so the rest of the
 * production pipeline (draft service, approval, Bundle.social publication) is
 * unchanged: only the generation component was replaced.
 *
 * The engine writes the reply in the language of the review (approved B4
 * behaviour). For a non-English review the reply is the suggested reply AND the
 * original-language reply, so the reviewer can publish the native-language text
 * through the existing UI paths.
 */
class ReviewReplyIntelligenceGenerator implements ReviewReplyGeneratorInterface
{
    public const PROVIDER_SLUG = 'review_reply_intelligence';

    public function __construct(
        private readonly ReviewReplyIntelligenceEngine $engine,
        private readonly ReviewReplyContextBuilder $contexts,
    ) {}

    public function providerSlug(): string
    {
        return self::PROVIDER_SLUG;
    }

    /**
     * The engine runs on the configured Greplio AI router provider (DeepSeek in
     * DEV), which is configured through .env — never hardcoded here.
     */
    public function isConfigured(?string $provider = null, ?string $model = null): bool
    {
        $provider = $provider ?: (string) config('services.greplio.ai_manager.provider', 'deepseek');
        $key = config("services.greplio.ai_manager.providers.{$provider}.api_key");

        if (! filled($key)) {
            return false;
        }

        $configuredModel = $model ?: config("services.greplio.ai_manager.providers.{$provider}.model");

        return filled($configuredModel);
    }

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult
    {
        $review = Review::query()
            ->with(['location', 'latestAnalysisResult', 'latestOpenRiskAlert', 'latestReportabilityAnalysis'])
            ->find($input->reviewId);

        if ($review === null) {
            throw new ReviewReplyIntelligenceGenerationException('review_not_found', retryable: false);
        }

        $context = $this->contexts->buildForReview(
            $review,
            $review->latestAnalysisResult,
            $input->recentReplyHistory,
            null,
            $this->extraReminders($input),
        );

        $outcome = $this->engine->run($context);

        if (! $outcome->succeeded() || blank($outcome->reply)) {
            throw new ReviewReplyIntelligenceGenerationException(
                failureReason: $outcome->error ?? 'review_reply_intelligence_'.Str::lower($outcome->outcome),
                retryable: $outcome->retryable,
                message: 'Review reply intelligence produced no publishable candidate ('.$outcome->outcome.').',
            );
        }

        $reviewLanguage = $this->reviewLanguage($review, $input);
        $reply = trim((string) $outcome->reply);

        return new ReviewReplyGenerationResult(
            draftText: $reply,
            provider: self::PROVIDER_SLUG,
            model: $outcome->model,
            promptVersion: $outcome->generatorVersion,
            safetyFlags: $outcome->policyFlags === []
                ? ['requires_manual_approval', 'review_reply_intelligence']
                : array_values(array_merge(['requires_manual_approval', 'review_reply_intelligence'], array_map(
                    fn (string $flag): string => 'policy_flag:'.$flag,
                    $outcome->policyFlags,
                ))),
            metadata: $this->metadata($outcome, $reviewLanguage),
        );
    }

    /**
     * A repair instruction issued by the production draft safety evaluator is
     * forwarded into the engine context, so the intelligence engine sees the
     * same constraints as any other generator.
     *
     * @return array<int, string>
     */
    private function extraReminders(ReviewReplyGenerationInput $input): array
    {
        if (blank($input->rewriteInstruction)) {
            return [];
        }

        return ['Additional mandatory correction for this reply: '.trim((string) $input->rewriteInstruction)];
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(ReviewReplyIntelligenceOutcome $outcome, string $reviewLanguage): array
    {
        $reviewLanguageCode = $reviewLanguage === 'en' ? null : $reviewLanguage;

        return [
            'intelligence' => $outcome->provenance(),
            'engine' => $outcome->engine,
            'engine_version' => $outcome->engineVersion,
            'review_language_code' => $reviewLanguageCode,
            // The engine writes in the review's language, so the
            // original-language reply is the engine reply itself.
            'original_language_reply_text' => $reviewLanguageCode === null ? null : (string) $outcome->reply,
            'attempts' => $outcome->generationAttempts,
        ];
    }

    private function reviewLanguage(Review $review, ReviewReplyGenerationInput $input): string
    {
        $language = strtolower(trim((string) ($review->original_language ?: $input->originalLanguage ?: '')));

        if ($language === '') {
            return 'en';
        }

        return substr(Str::before($language, '-'), 0, 2) ?: 'en';
    }
}
