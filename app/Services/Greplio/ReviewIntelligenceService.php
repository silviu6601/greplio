<?php

namespace App\Services\Greplio;

use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewAnalysisSource;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ReviewIntelligenceService
{
    private const VERSION = 'v1';

    /**
     * @var array<string, array<int, string>>
     */
    private array $riskKeywords = [
        'safety' => ['safety', 'unsafe', 'dangerous', 'injury', 'injured', 'sick', 'food poisoning', 'allergic', 'allergy'],
        'legal' => ['legal', 'lawsuit', 'lawyer', 'attorney', 'police'],
        'fraud_theft' => ['scam', 'fraud', 'stolen', 'theft'],
        'discrimination' => ['discrimination', 'racist', 'harassment', 'abuse'],
        'cleanliness' => ['dirty', 'mold', 'infestation', 'cockroach', 'bedbug', 'bed bug'],
        'service' => ['rude', 'manager'],
        'wait_time' => ['wait', 'delay', 'ignored'],
        'billing' => ['refund', 'overcharged', 'charged', 'billing'],
        'avoidance' => ['never again', 'avoid', 'worst'],
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private array $topicKeywords = [
        'service' => ['service', 'customer service', 'support', 'helpful'],
        'wait_time' => ['wait', 'delay', 'slow', 'quick', 'fast', 'line'],
        'staff' => ['staff', 'manager', 'employee', 'team', 'server', 'friendly', 'rude'],
        'cleanliness' => ['clean', 'dirty', 'mold', 'cockroach', 'bedbug', 'spotless'],
        'price' => ['price', 'expensive', 'cheap', 'value', 'cost'],
        'billing' => ['billing', 'charged', 'overcharged', 'refund', 'invoice'],
        'food_quality' => ['food', 'meal', 'coffee', 'drink', 'taste', 'delicious', 'undercooked'],
        'atmosphere' => ['atmosphere', 'music', 'loud', 'quiet', 'views', 'ambience', 'vibe'],
        'location' => ['location', 'parking', 'area', 'nearby', 'downtown'],
        'booking' => ['booking', 'appointment', 'reservation', 'schedule'],
        'communication' => ['communication', 'called', 'email', 'message', 'ignored'],
        'safety' => ['safe', 'unsafe', 'injury', 'dangerous', 'sick', 'allergy'],
        'legal' => ['legal', 'lawsuit', 'police', 'lawyer', 'attorney'],
    ];

    /**
     * @var array<int, string>
     */
    private array $positiveCues = [
        'amazing',
        'excellent',
        'friendly',
        'great',
        'helpful',
        'loved',
        'perfect',
        'professional',
        'quick',
        'recommend',
        'thanks',
        'wonderful',
    ];

    /**
     * @var array<int, string>
     */
    private array $negativeCues = [
        'avoid',
        'bad',
        'dirty',
        'disappointed',
        'ignored',
        'never again',
        'overcharged',
        'refund',
        'rude',
        'scam',
        'sick',
        'slow',
        'terrible',
        'wait',
        'worst',
    ];

    /**
     * @var array<string, array<int, string>>
     */
    private array $languageSignals = [
        'ro' => ['mulțumim', 'multumim', 'și', 'pentru', 'foarte', 'mâncare', 'servire', 'ă', 'â', 'î', 'ș', 'ț'],
        'en' => ['the', 'and', 'very', 'thank', 'great', 'service', 'food', 'was'],
        'es' => ['gracias', 'muy', 'servicio', 'comida', 'fue', 'por', 'para', 'la', 'el'],
    ];

    public function __construct(
        private IndustryOnboardingPackService $industryOnboardingPackService,
        private ReviewRiskAlertService $reviewRiskAlertService,
        private ReviewReplyDraftService $reviewReplyDraftService,
    ) {}

    /**
     * @param  array{industry_keywords?: array<int, string>}  $options
     */
    public function analyze(ReviewAnalysisSource $analysisSource, array $options = []): ReviewAnalysisResult
    {
        $analysisSource->loadMissing(['review', 'tenant']);

        $review = $analysisSource->review;
        $input = $analysisSource->input_json ?? [];
        $rating = $this->rating($input, $review);
        $reviewHighlights = $this->reviewHighlights($input);
        $text = $this->analysisText($input, $reviewHighlights);
        $ownerAnswer = trim((string) ($input['owner_answer'] ?? $review?->owner_answer ?? $review?->owner_reply_text ?? ''));
        $hasOwnerAnswer = (bool) ($input['has_owner_answer'] ?? filled($ownerAnswer));

        $topics = $this->topics($text, $reviewHighlights);
        $matchedRiskCategories = $this->matchedRiskCategories($text, $analysisSource, $options);
        $riskScore = $this->riskScore($rating, $matchedRiskCategories);
        $riskLevel = $this->riskLevel($riskScore);
        $sentiment = $this->sentiment($rating, $text, $reviewHighlights);
        $ownerReplyQuality = $this->ownerReplyQuality($ownerAnswer, $hasOwnerAnswer, $riskScore);
        $replyNeeded = $this->replyNeeded($hasOwnerAnswer, $rating, $riskLevel, $ownerReplyQuality);
        $complaintCategories = $this->complaintCategories($matchedRiskCategories, $rating, $reviewHighlights, $topics);
        $praiseCategories = $this->praiseCategories($rating, $reviewHighlights, $topics, $text);
        $recommendedAction = $this->recommendedAction($riskLevel, $replyNeeded, $hasOwnerAnswer);

        $analysisResult = ReviewAnalysisResult::query()->updateOrCreate([
            'review_id' => $analysisSource->review_id,
            'analysis_version' => self::VERSION,
        ], [
            'tenant_id' => $analysisSource->tenant_id,
            'location_id' => $analysisSource->location_id,
            'review_analysis_source_id' => $analysisSource->id,
            'sentiment' => $sentiment,
            'risk_score' => $riskScore,
            'risk_level' => $riskLevel,
            'reply_needed' => $replyNeeded,
            'detected_language' => $this->detectedLanguage($input),
            'topics' => $topics,
            'complaint_categories' => $complaintCategories,
            'praise_categories' => $praiseCategories,
            'review_highlights' => $reviewHighlights,
            'owner_reply_quality' => $ownerReplyQuality,
            'recommended_action' => $recommendedAction,
            'summary' => $this->summary($sentiment, $rating, $topics, $matchedRiskCategories, $replyNeeded, $hasOwnerAnswer),
            'analyzed_at' => now(),
        ]);

        $this->reviewRiskAlertService->process($analysisResult);
        $this->createReplyDraft($analysisResult);

        return $analysisResult;
    }

    private function createReplyDraft(ReviewAnalysisResult $analysisResult): void
    {
        if (! $analysisResult->reply_needed) {
            return;
        }

        try {
            $this->reviewReplyDraftService->createOrUpdateDraftFromAnalysis($analysisResult);
        } catch (Throwable $exception) {
            Log::warning('greplio.review_reply_draft.generation_failed', [
                'tenant_id' => $analysisResult->tenant_id,
                'location_id' => $analysisResult->location_id,
                'review_id' => $analysisResult->review_id,
                'review_analysis_result_id' => $analysisResult->id,
                'exception_class' => $exception::class,
                'message' => Str::limit($exception->getMessage(), 180, ''),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function rating(array $input, ?Review $review): ?int
    {
        $rating = $input['rating_value'] ?? $review?->rating;

        return is_numeric($rating) ? (int) $rating : null;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function detectedLanguage(array $input): ?string
    {
        $language = $input['original_language'] ?? null;

        if (filled($language)) {
            return (string) $language;
        }

        $text = implode(' ', array_filter([
            $input['review_text'] ?? null,
            $input['original_review_text'] ?? null,
        ]));

        return $this->detectLanguageFromText($text);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<int, mixed>
     */
    private function reviewHighlights(array $input): array
    {
        $reviewHighlights = $input['review_highlights'] ?? [];

        return is_array($reviewHighlights) ? array_values($reviewHighlights) : [];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<int, mixed>  $reviewHighlights
     */
    private function analysisText(array $input, array $reviewHighlights): string
    {
        $parts = [
            $input['review_text'] ?? null,
            $input['original_review_text'] ?? null,
        ];

        foreach ($reviewHighlights as $highlight) {
            $parts = array_merge($parts, $this->highlightStrings($highlight));
        }

        return Str::of(implode(' ', array_filter($parts, fn (mixed $part): bool => filled($part))))
            ->lower()
            ->squish()
            ->toString();
    }

    /**
     * @return array<int, string>
     */
    private function matchedRiskCategories(string $text, ReviewAnalysisSource $analysisSource, array $options): array
    {
        $matches = [];

        foreach ($this->riskKeywords as $category => $keywords) {
            if ($this->containsAny($text, $keywords)) {
                $matches[] = $category;
            }
        }

        $industryKeywords = $options['industry_keywords']
            ?? ($analysisSource->tenant === null ? [] : $this->industryOnboardingPackService->industryKeywordsForTenant($analysisSource->tenant));

        if ($this->containsAny($text, $industryKeywords)) {
            $matches[] = 'industry';
        }

        return array_values(array_unique($matches));
    }

    /**
     * @param  array<int, string>  $matchedRiskCategories
     */
    private function riskScore(?int $rating, array $matchedRiskCategories): int
    {
        $score = match ($rating) {
            5 => 5,
            4 => 10,
            3 => 25,
            2 => 55,
            1 => 75,
            default => 0,
        };

        foreach ($matchedRiskCategories as $category) {
            $score += match ($category) {
                'safety', 'legal', 'fraud_theft', 'discrimination' => 20,
                'cleanliness', 'avoidance', 'industry' => 15,
                default => 10,
            };
        }

        return min(100, $score);
    }

    private function riskLevel(int $riskScore): string
    {
        return match (true) {
            $riskScore >= 80 => 'critical',
            $riskScore >= 60 => 'high',
            $riskScore >= 40 => 'medium',
            $riskScore >= 20 => 'low',
            default => 'none',
        };
    }

    /**
     * @param  array<int, mixed>  $reviewHighlights
     */
    private function sentiment(?int $rating, string $text, array $reviewHighlights): string
    {
        if ($rating === null && blank($text)) {
            return 'unknown';
        }

        $hasPositiveCue = $this->containsAny($text, $this->positiveCues) || $this->hasHighlightAssessment($reviewHighlights, ['positive', 'best']);
        $hasNegativeCue = $this->containsAny($text, $this->negativeCues) || $this->hasHighlightAssessment($reviewHighlights, ['negative', 'worst']);

        if ($hasPositiveCue && $hasNegativeCue) {
            return 'mixed';
        }

        if ($rating !== null && $rating >= 4 && ! $hasNegativeCue) {
            return 'positive';
        }

        if ($rating === 3) {
            return $hasNegativeCue ? 'mixed' : 'neutral';
        }

        if ($rating !== null && $rating <= 2) {
            return 'negative';
        }

        if ($hasPositiveCue) {
            return 'positive';
        }

        if ($hasNegativeCue) {
            return 'negative';
        }

        return 'unknown';
    }

    private function ownerReplyQuality(string $ownerAnswer, bool $hasOwnerAnswer, int $riskScore): string
    {
        if (! $hasOwnerAnswer || blank($ownerAnswer)) {
            return 'none';
        }

        $answer = Str::of($ownerAnswer)->lower()->squish()->toString();
        $acknowledges = $this->containsAny($answer, ['sorry', 'apologize', 'understand', 'concern', 'issue', 'experience']);
        $thanks = $this->containsAny($answer, ['thank', 'appreciate']);
        $action = $this->containsAny($answer, ['contact', 'call', 'email', 'follow up', 'manager', 'address', 'resolve']);

        if (mb_strlen($answer) < 25 || in_array($answer, ['thanks', 'thank you', 'thanks for visiting'], true)) {
            return 'weak';
        }

        if ($acknowledges && $thanks && $action) {
            return 'strong';
        }

        if ($acknowledges || $thanks) {
            return 'good';
        }

        return 'weak';
    }

    private function replyNeeded(bool $hasOwnerAnswer, ?int $rating, string $riskLevel, string $ownerReplyQuality): bool
    {
        if ($hasOwnerAnswer && $ownerReplyQuality === 'strong' && in_array($riskLevel, ['none', 'low'], true)) {
            return false;
        }

        if (! $hasOwnerAnswer) {
            return true;
        }

        if ($rating !== null && $rating <= 3) {
            return true;
        }

        return in_array($riskLevel, ['medium', 'high', 'critical'], true);
    }

    /**
     * @param  array<int, mixed>  $reviewHighlights
     * @return array<int, string>
     */
    private function topics(string $text, array $reviewHighlights): array
    {
        $topics = [];

        foreach ($this->topicKeywords as $topic => $keywords) {
            if ($this->containsAny($text, $keywords)) {
                $topics[] = $topic;
            }
        }

        foreach ($reviewHighlights as $highlight) {
            foreach ($this->highlightStrings($highlight) as $highlightText) {
                foreach ($this->topicKeywords as $topic => $keywords) {
                    if ($this->containsAny(Str::of($highlightText)->lower()->toString(), $keywords)) {
                        $topics[] = $topic;
                    }
                }
            }
        }

        return array_values(array_unique($topics));
    }

    /**
     * @param  array<int, string>  $matchedRiskCategories
     * @param  array<int, mixed>  $reviewHighlights
     * @param  array<int, string>  $topics
     * @return array<int, string>
     */
    private function complaintCategories(array $matchedRiskCategories, ?int $rating, array $reviewHighlights, array $topics): array
    {
        $categories = $matchedRiskCategories;

        if ($rating !== null && $rating <= 2) {
            $categories[] = 'low_rating';
        }

        if ($this->hasHighlightAssessment($reviewHighlights, ['negative', 'bad', 'worst'])) {
            $categories = array_merge($categories, array_diff($topics, ['general']));
        }

        return array_values(array_unique($categories));
    }

    /**
     * @param  array<int, mixed>  $reviewHighlights
     * @param  array<int, string>  $topics
     * @return array<int, string>
     */
    private function praiseCategories(?int $rating, array $reviewHighlights, array $topics, string $text): array
    {
        $categories = [];

        if ($rating !== null && $rating >= 4) {
            $categories = array_merge($categories, array_diff($topics, ['general']));
        }

        if ($this->containsAny($text, $this->positiveCues) || $this->hasHighlightAssessment($reviewHighlights, ['positive', 'good', 'best'])) {
            $categories = array_merge($categories, array_diff($topics, ['general']));
        }

        return array_values(array_unique($categories));
    }

    private function recommendedAction(string $riskLevel, bool $replyNeeded, bool $hasOwnerAnswer): string
    {
        if (in_array($riskLevel, ['high', 'critical'], true)) {
            return 'escalate_to_manager';
        }

        if ($replyNeeded && $riskLevel === 'medium' && ! $hasOwnerAnswer) {
            return 'reply_now';
        }

        if ($riskLevel === 'low') {
            return 'monitor';
        }

        if (! $replyNeeded && $hasOwnerAnswer) {
            return 'no_action_needed';
        }

        return $replyNeeded ? 'draft_reply' : 'monitor';
    }

    /**
     * @param  array<int, string>  $topics
     * @param  array<int, string>  $matchedRiskCategories
     */
    private function summary(string $sentiment, ?int $rating, array $topics, array $matchedRiskCategories, bool $replyNeeded, bool $hasOwnerAnswer): string
    {
        $ratingText = $rating === null ? 'unrated' : "{$rating}-star";
        $topicText = implode(' and ', array_slice($topics, 0, 2));
        $summary = Str::headline($sentiment)." {$ratingText} review mentioning {$topicText}.";

        if ($matchedRiskCategories !== []) {
            $summary .= ' Risk signals: '.implode(', ', array_slice($matchedRiskCategories, 0, 2)).'.';
        }

        if ($replyNeeded) {
            return $summary.' Reply needed.';
        }

        return $summary.($hasOwnerAnswer ? ' Owner has replied.' : ' No action needed.');
    }

    /**
     * @param  array<int, string>  $needles
     */
    private function containsAny(string $text, array $needles): bool
    {
        $needles = collect($needles)
            ->filter(fn (mixed $needle): bool => filled($needle))
            ->map(fn (mixed $needle): string => Str::of((string) $needle)->lower()->squish()->toString())
            ->all();

        return $needles !== [] && Str::contains($text, $needles);
    }

    private function detectLanguageFromText(string $text): ?string
    {
        if (blank($text)) {
            return null;
        }

        $normalized = ' '.Str::of($text)->lower()->toString().' ';
        $scores = [];

        foreach ($this->languageSignals as $language => $signals) {
            $scores[$language] = 0;

            foreach ($signals as $signal) {
                $scores[$language] += mb_strlen($signal) === 1
                    ? substr_count($normalized, $signal) * 2
                    : substr_count($normalized, ' '.$signal.' ');
            }
        }

        arsort($scores);
        $topLanguage = array_key_first($scores);
        $topScore = $scores[$topLanguage] ?? 0;
        $runnerUpScore = count($scores) > 1 ? array_values($scores)[1] : 0;

        return $topScore >= 2 && $topScore !== $runnerUpScore ? $topLanguage : null;
    }

    /**
     * @param  array<int, mixed>  $reviewHighlights
     * @param  array<int, string>  $assessments
     */
    private function hasHighlightAssessment(array $reviewHighlights, array $assessments): bool
    {
        foreach ($reviewHighlights as $highlight) {
            $assessment = Str::of((string) data_get($highlight, 'assessment'))->lower()->toString();

            if (Str::contains($assessment, $assessments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function highlightStrings(mixed $highlight): array
    {
        if (is_string($highlight) || is_numeric($highlight)) {
            return [(string) $highlight];
        }

        if (! is_array($highlight)) {
            return [];
        }

        $strings = [];

        foreach (Arr::dot($highlight) as $value) {
            if (is_string($value) || is_numeric($value)) {
                $strings[] = (string) $value;
            }
        }

        return $strings;
    }
}
