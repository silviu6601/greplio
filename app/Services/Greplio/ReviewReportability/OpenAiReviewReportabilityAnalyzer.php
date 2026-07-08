<?php

namespace App\Services\Greplio\ReviewReportability;

use App\Models\Review;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class OpenAiReviewReportabilityAnalyzer implements ReviewReportabilityAnalyzerInterface
{
    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function analyze(Review $review, array $context = []): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('openai_reportability_not_configured');
        }

        $startedAt = microtime(true);
        $maxOutputTokens = $this->maxOutputTokens();
        $reasoningEffort = $this->reasoningEffort();

        try {
            $response = Http::withToken($this->apiKey())
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->post($this->endpoint('/responses'), [
                    'model' => $this->model(),
                    'instructions' => $this->instructions(),
                    'input' => json_encode([
                        'task' => 'Assess whether this low-rating Google review may plausibly violate Google review/content policy. Return JSON only.',
                        'safe_review_context' => $this->safeReviewContext($review),
                        'safe_policy_summaries' => $context['policy_summaries'] ?? [],
                        'google_policy_rule_pack' => $context['policy_rule_pack'] ?? [],
                        'prompt_version' => (string) ($context['prompt_version'] ?? 'v1'),
                    ], JSON_THROW_ON_ERROR),
                    'reasoning' => [
                        'effort' => $reasoningEffort,
                    ],
                    'max_output_tokens' => $maxOutputTokens,
                ]);
        } catch (ConnectionException) {
            $this->logGeneration($review, $startedAt, $maxOutputTokens, $reasoningEffort, false, 'openai_reportability_network_error');

            throw new RuntimeException('openai_reportability_network_error');
        } catch (Throwable) {
            $this->logGeneration($review, $startedAt, $maxOutputTokens, $reasoningEffort, false, 'openai_reportability_request_failed');

            throw new RuntimeException('openai_reportability_request_failed');
        }

        $payload = $response->json();
        $payload = is_array($payload) ? $payload : null;

        if ($response->failed()) {
            $this->logGeneration($review, $startedAt, $maxOutputTokens, $reasoningEffort, false, 'openai_reportability_http_'.$response->status(), $payload);

            throw new RuntimeException('openai_reportability_http_'.$response->status());
        }

        $json = $this->extractText($payload);
        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            $this->logGeneration($review, $startedAt, $maxOutputTokens, $reasoningEffort, false, 'openai_reportability_invalid_json', $payload);

            throw new RuntimeException('openai_reportability_invalid_json');
        }

        $decoded['metadata'] = array_merge((array) ($decoded['metadata'] ?? []), [
            'analyzer' => 'openai_v1',
            'model' => $this->model(),
        ]);

        $this->logGeneration($review, $startedAt, $maxOutputTokens, $reasoningEffort, true, null, $payload);

        return $decoded;
    }

    public function isConfigured(): bool
    {
        return filled($this->apiKey()) && filled($this->model());
    }

    private function apiKey(): string
    {
        return (string) config('services.greplio.openai_api_key', config('services.openai.api_key'));
    }

    private function model(): string
    {
        return (string) config('services.greplio.review_reportability_model');
    }

    public function maxOutputTokens(): int
    {
        return max(500, min(1000, (int) config('services.greplio.review_reportability_max_output_tokens', 900)));
    }

    public function reasoningEffort(): string
    {
        $effort = (string) config('services.greplio.review_reportability_reasoning_effort', 'low');

        return in_array($effort, ['minimal', 'low', 'medium'], true) ? $effort : 'low';
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1'), '/').$path;
    }

    private function instructions(): string
    {
        return implode("\n", [
            'Return only strict JSON with keys: status, google_report_category, confidence_score, confidence_level, evidence_snippets, matched_signals, missing_evidence, recommended_google_reason, suggested_report_note, suggested_public_response, owner_action_checklist, disclaimer.',
            'Allowed status values: not_reportable, insufficient_evidence, needs_human_review, possibly_reportable, likely_reportable.',
            'Allowed google_report_category values: low_quality_information, profanity, harmful, bullying_or_harassment, discrimination_or_hate_speech, personal_information, not_helpful, or null.',
            'Use only the safe_review_context, safe_policy_summaries, and google_policy_rule_pack.',
            'Use the google_policy_rule_pack as the source of truth for category labels, evidence examples, and what is not enough evidence.',
            'Do not claim Google will remove the review.',
            'Be conservative: normal negative customer experiences are usually not reportable.',
            'Do not recommend reporting a review only because it is negative, angry, 1-star, says "scam", or complains about reservations, price, wait time, staff, service, disorganization, management, or event handling.',
            'Do not output old broad categories such as fake_engagement_or_spam, dangerous_or_illegal_content, rating_manipulation, conflict_of_interest, misrepresentation, or spam as google_report_category.',
            'Use low_quality_information only for off-topic, ads/solicitation, gibberish, meaningless, or repetitive duplicate content with evidence.',
            'Use harmful only for self-harm, misuse of dangerous items/substances, or graphic violence instructions/details/encouragement.',
            'Classify personal information only when the review exposes sensitive personal data such as phone, email, home address, payment details, or government identifiers.',
            'Use bullying_or_harassment only when the review personally attacks a specific individual.',
            'Use discrimination_or_hate_speech only when the review attacks a person or group based on protected identity. A discrimination complaint alone is not hate content by the reviewer.',
            'Use needs_human_review with null google_report_category for serious business accusations such as scam, false advertising, they lied, misleading charges, or event disputes unless an exact Google category clearly applies.',
            'Evidence snippets must be exact review quotes or clear metadata facts. Do not output internal topic labels. If no clear policy evidence exists, use "No clear Google policy evidence found."',
            'When status is not_reportable, insufficient_evidence, or needs_human_review without a matching category, use null for google_report_category and suggested_report_note.',
            'Only create suggested_report_note for possibly_reportable or likely_reportable reviews with a non-null google_report_category and useful evidence.',
            'Do not include raw provider payloads, profile URLs, images, prompts, secrets, or API keys.',
            'For legal or defamation issues, use status needs_human_review and recommend legal counsel.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function safeReviewContext(Review $review): array
    {
        $review->loadMissing(['location', 'latestAnalysisResult']);

        return [
            'rating' => (int) $review->rating,
            'rating_max' => (int) $review->rating_max,
            'review_text' => Str::limit((string) $review->review_text, 1200, ''),
            'original_review_text' => Str::limit((string) $review->original_review_text, 1200, ''),
            'original_language' => $review->original_language,
            'owner_answer_present' => filled($review->owner_answer ?? $review->owner_reply_text) || (bool) $review->has_owner_answer || (bool) $review->is_answered,
            'review_url_present' => filled($review->review_url),
            'location_name' => $review->location?->name,
            'business_context' => [
                'city' => $review->location?->city,
                'state' => $review->location?->state,
                'country' => $review->location?->country,
            ],
            'analysis_topics' => $review->latestAnalysisResult?->topics ?? [],
            'analysis_complaint_categories' => $review->latestAnalysisResult?->complaint_categories ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function extractText(?array $payload): string
    {
        $outputText = data_get($payload, 'output_text');

        if (is_string($outputText) && trim($outputText) !== '') {
            return trim($outputText);
        }

        foreach ((array) data_get($payload, 'output', []) as $output) {
            foreach ((array) data_get($output, 'content', []) as $content) {
                $text = data_get($content, 'text');

                if (is_string($text) && trim($text) !== '') {
                    return trim($text);
                }
            }
        }

        $chatCompletionText = data_get($payload, 'choices.0.message.content');

        return is_string($chatCompletionText) ? trim($chatCompletionText) : '';
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function logGeneration(Review $review, float $startedAt, int $maxOutputTokens, string $reasoningEffort, bool $success, ?string $failureReason = null, ?array $payload = null): void
    {
        $context = [
            'feature' => 'review_reportability',
            'provider' => 'openai',
            'model' => $this->model(),
            'tenant_id' => $review->tenant_id,
            'location_id' => $review->location_id,
            'review_id' => $review->id,
            'max_output_tokens' => $maxOutputTokens,
            'reasoning_effort' => $reasoningEffort,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'success' => $success,
            'failure_reason' => $failureReason,
            'token_usage' => [
                'input_tokens' => $this->integerOrNull(data_get($payload, 'usage.input_tokens') ?? data_get($payload, 'usage.prompt_tokens')),
                'output_tokens' => $this->integerOrNull(data_get($payload, 'usage.output_tokens') ?? data_get($payload, 'usage.completion_tokens')),
                'total_tokens' => $this->integerOrNull(data_get($payload, 'usage.total_tokens')),
            ],
        ];

        if ($success) {
            Log::info('AI review reportability analysis completed.', $context);

            return;
        }

        Log::warning('AI review reportability analysis failed.', $context);
    }

    private function integerOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
