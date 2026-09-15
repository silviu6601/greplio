<?php

namespace App\Services\Greplio\ReviewReplies\Intelligence;

use InvalidArgumentException;

/**
 * Step 25A — a single quality director verdict for one candidate reply.
 *
 * The judge must answer the four required questions explicitly and score every
 * rubric criterion. Missing answers are a hard error: the benchmark may never
 * silently accept a verdict that did not reason about retention or recovery.
 */
final class ReviewReplyQualityDirectorJudgement
{
    public const VERDICT_PASS = 'PASS';

    public const VERDICT_RETRY = 'RETRY';

    public const DEFAULT_PASS_THRESHOLD = 70;

    /**
     * @param  array<string, int>  $criterionScores
     */
    public function __construct(
        public readonly array $criterionScores,
        public readonly RelationshipGoal $relationshipGoal,
        public readonly CtaStrategy $ctaStrategy,
        public readonly bool $ctaNatural,
        public readonly bool $missedRetentionOrRecoveryOpportunity,
        public readonly ?string $missedOpportunityExplanation = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fromJudgePayload(array $payload): self
    {
        foreach (array_keys(ReviewReplyQualityDirectorRubric::REQUIRED_JUDGE_ANSWERS) as $requiredAnswer) {
            if (! array_key_exists($requiredAnswer, $payload)) {
                throw new InvalidArgumentException("Quality director payload is missing the required answer: {$requiredAnswer}");
            }
        }

        if (! array_key_exists(ReviewReplyQualityDirectorRubric::CRITERION_SCORES_KEY, $payload)) {
            throw new InvalidArgumentException('Quality director payload is missing CRITERION_SCORES.');
        }

        $relationshipGoal = RelationshipGoal::tryFrom((string) $payload['RELATIONSHIP_GOAL'])
            ?? throw new InvalidArgumentException('RELATIONSHIP_GOAL must be one of: '.implode(', ', RelationshipGoal::values()));

        $ctaStrategy = CtaStrategy::tryFrom((string) $payload['CTA_STRATEGY'])
            ?? throw new InvalidArgumentException('CTA_STRATEGY must be one of: '.implode(', ', CtaStrategy::values()));

        $missedOpportunity = self::answerToBool($payload['MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY'], 'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY');
        $explanation = $payload[ReviewReplyQualityDirectorRubric::MISSED_OPPORTUNITY_EXPLANATION_KEY] ?? null;
        $explanation = is_string($explanation) && trim($explanation) !== '' ? trim($explanation) : null;

        if ($missedOpportunity && $explanation === null) {
            throw new InvalidArgumentException('A missed retention or recovery opportunity must explain what better next step was available.');
        }

        $scores = $payload[ReviewReplyQualityDirectorRubric::CRITERION_SCORES_KEY];

        if (! is_array($scores)) {
            throw new InvalidArgumentException('CRITERION_SCORES must be a map of criterion key to score.');
        }

        return new self(
            criterionScores: self::normaliseScores($scores),
            relationshipGoal: $relationshipGoal,
            ctaStrategy: $ctaStrategy,
            ctaNatural: self::answerToBool($payload['CTA_NATURAL'], 'CTA_NATURAL'),
            missedRetentionOrRecoveryOpportunity: $missedOpportunity,
            missedOpportunityExplanation: $explanation,
        );
    }

    public function total(): int
    {
        return array_sum($this->criterionScores);
    }

    /**
     * The RETRY rule from Step 25A outranks grammar and polish: a missed
     * retention or recovery opportunity always returns RETRY.
     */
    public function verdict(int $passThreshold = self::DEFAULT_PASS_THRESHOLD): string
    {
        if ($this->missedRetentionOrRecoveryOpportunity) {
            return self::VERDICT_RETRY;
        }

        return $this->total() >= $passThreshold
            ? self::VERDICT_PASS
            : self::VERDICT_RETRY;
    }

    public function verdictReason(int $passThreshold = self::DEFAULT_PASS_THRESHOLD): string
    {
        if ($this->missedRetentionOrRecoveryOpportunity) {
            return 'Missed retention or recovery opportunity: '.($this->missedOpportunityExplanation ?? 'no explanation supplied');
        }

        if ($this->total() >= $passThreshold) {
            return 'Reply meets the quality director threshold.';
        }

        $totalWeight = ReviewReplyQualityDirectorRubric::TOTAL_WEIGHT;

        return "Reply scored {$this->total()} of {$totalWeight}, below the {$passThreshold} benchmark threshold.";
    }

    /**
     * @return array{
     *     RELATIONSHIP_GOAL: string,
     *     CTA_STRATEGY: string,
     *     CTA_NATURAL: bool,
     *     MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY: bool,
     *     MISSED_OPPORTUNITY_EXPLANATION: ?string,
     *     CRITERION_SCORES: array<string, int>,
     *     TOTAL: int,
     *     VERDICT: string
     * }
     */
    public function toArray(int $passThreshold = self::DEFAULT_PASS_THRESHOLD): array
    {
        return [
            'RELATIONSHIP_GOAL' => $this->relationshipGoal->value,
            'CTA_STRATEGY' => $this->ctaStrategy->value,
            'CTA_NATURAL' => $this->ctaNatural,
            'MISSED_RETENTION_OR_RECOVERY_OPPORTUNITY' => $this->missedRetentionOrRecoveryOpportunity,
            'MISSED_OPPORTUNITY_EXPLANATION' => $this->missedOpportunityExplanation,
            'CRITERION_SCORES' => $this->criterionScores,
            'TOTAL' => $this->total(),
            'VERDICT' => $this->verdict($passThreshold),
        ];
    }

    /**
     * @param  array<string, mixed>  $scores
     * @return array<string, int>
     */
    private static function normaliseScores(array $scores): array
    {
        $normalised = [];

        foreach (ReviewReplyQualityDirectorRubric::keys() as $key) {
            if (! array_key_exists($key, $scores)) {
                throw new InvalidArgumentException("Quality director score missing for criterion: {$key}");
            }

            $score = $scores[$key];

            if (! is_int($score) && ! (is_string($score) && ctype_digit($score))) {
                throw new InvalidArgumentException("Quality director score for {$key} must be an integer.");
            }

            $score = (int) $score;
            $weight = ReviewReplyQualityDirectorRubric::weightFor($key);

            if ($score < 0 || $score > $weight) {
                throw new InvalidArgumentException("Quality director score for {$key} must be between 0 and {$weight}.");
            }

            $normalised[$key] = $score;
        }

        return $normalised;
    }

    private static function answerToBool(mixed $value, string $key): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $normalised = strtoupper(trim($value));

            if ($normalised === 'YES' || $normalised === 'TRUE') {
                return true;
            }

            if ($normalised === 'NO' || $normalised === 'FALSE') {
                return false;
            }
        }

        throw new InvalidArgumentException("{$key} must be YES or NO.");
    }
}
