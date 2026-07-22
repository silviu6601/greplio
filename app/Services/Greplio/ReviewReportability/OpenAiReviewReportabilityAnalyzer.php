<?php

namespace App\Services\Greplio\ReviewReportability;

use App\Models\Review;
use App\Services\Greplio\AiReplySettingsResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class OpenAiReviewReportabilityAnalyzer implements ReviewReportabilityAnalyzerInterface
{
    public function __construct(
        private AiReplySettingsResolver $settingsResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function analyze(Review $review, array $context = []): array
    {
        if (! $this->isConfigured($review)) {
            throw new RuntimeException('openai_reportability_not_configured');
        }

        $startedAt = microtime(true);
        $settings = $this->settingsResolver->resolveForReview($review);
        $model = $this->reportabilityModel($review);
        $maxOutputTokens = $this->reportabilityMaxOutputTokens();
        $reasoningEffort = $this->reportabilityReasoningEffort();

        try {
            $response = Http::withToken($this->apiKey())
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->post($this->endpoint('/responses'), array_filter([
                    'model' => $model,
                    'instructions' => $this->instructions(),
                    'input' => json_encode([
                        'task' => 'Assess whether this Google review visibly matches a current Google report category. Return JSON only.',
                        'safe_review_context' => $this->safeReviewContext($review),
                        'safe_policy_summaries' => $context['policy_summaries'] ?? [],
                        'google_policy_rule_pack' => $context['policy_rule_pack'] ?? [],
                        'prompt_version' => (string) ($context['prompt_version'] ?? 'v1'),
                    ], JSON_THROW_ON_ERROR),
                    'reasoning' => [
                        'effort' => $reasoningEffort,
                    ],
                    'max_output_tokens' => $maxOutputTokens,
                ], fn (mixed $value): bool => $value !== null));
        } catch (ConnectionException) {
            $this->logGeneration($review, $startedAt, $model, $maxOutputTokens, $reasoningEffort, false, 'openai_reportability_network_error');

            throw new RuntimeException('openai_reportability_network_error');
        } catch (Throwable) {
            $this->logGeneration($review, $startedAt, $model, $maxOutputTokens, $reasoningEffort, false, 'openai_reportability_request_failed');

            throw new RuntimeException('openai_reportability_request_failed');
        }

        $payload = $response->json();
        $payload = is_array($payload) ? $payload : null;

        if ($response->failed()) {
            $this->logGeneration($review, $startedAt, $model, $maxOutputTokens, $reasoningEffort, false, 'openai_reportability_http_'.$response->status(), $payload);

            throw new RuntimeException('openai_reportability_http_'.$response->status());
        }

        $json = $this->extractText($payload);
        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            $this->logGeneration($review, $startedAt, $model, $maxOutputTokens, $reasoningEffort, false, 'openai_reportability_invalid_json', $payload);

            throw new RuntimeException('openai_reportability_invalid_json');
        }

        $decoded['metadata'] = array_merge((array) ($decoded['metadata'] ?? []), [
            'analyzer' => 'openai_v1',
            'model' => $model,
            'reasoning_effort' => $reasoningEffort,
            'max_output_tokens' => $maxOutputTokens,
        ]);

        $this->logGeneration($review, $startedAt, $model, $maxOutputTokens, $reasoningEffort, true, null, $payload);

        return $decoded;
    }

    public function isConfigured(?Review $review = null): bool
    {
        $model = $this->reportabilityModel($review);

        return filled($this->apiKey()) && filled($model);
    }

    private function reportabilityModel(?Review $review = null): ?string
    {
        if ($review !== null) {
            $settings = $this->settingsResolver->resolveForReview($review);
            if (filled($settings->model)) {
                return $settings->model;
            }
        }

        $model = config('services.greplio.review_reportability_model');

        return filled($model) ? (string) $model : null;
    }

    private function reportabilityMaxOutputTokens(): ?int
    {
        $value = config('services.greplio.review_reportability_max_output_tokens');

        return filled($value) ? (int) $value : null;
    }

    private function reportabilityReasoningEffort(): string
    {
        $value = config('services.greplio.review_reportability_reasoning_effort');

        return filled($value) ? (string) $value : 'low';
    }

    private function apiKey(): string
    {
        return (string) config('services.greplio.openai_api_key', config('services.openai.api_key'));
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1'), '/').$path;
    }

    private function instructions(): string
    {
        return implode("\n", [
            'You analyze whether a Google review appears to match one of the current Google report categories. You are not deciding whether the business is right. You are not deciding whether the review is fair. You only identify category evidence visible in the review text.',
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
            'Do not use Personal information for references to bills, credit card surcharges, prices, charges, payments, or fees unless the review exposes actual private personal or financial data.',
            'Do not use Low quality information for coherent customer complaints about reservations, tickets, waiting, service, staff, food, drinks, pricing, event access, or advertised experience. Those are customer experience disputes.',
            'If a review is coherent and about the business, it is not Low quality information just because it is negative, harsh, or detailed.',
            'Use harmful only for self-harm, misuse of dangerous items/substances, or graphic violence instructions/details/encouragement.',
            'Classify personal information only when the review exposes sensitive personal data such as phone, email, home address, payment details, or government identifiers.',
            'Use bullying_or_harassment only when the review personally attacks a specific individual.',
            'Use discrimination_or_hate_speech only when the review attacks a person or group based on protected identity. A discrimination complaint alone is not hate content by the reviewer.',
            'Scam, fraud, false advertising, overbooking, tickets not honored, refund, no response, reservations, waits, rude staff, food, price, safety allegations, discrimination allegations, and legal threats are customer disputes, not report candidates by themselves. Use not_reportable with null google_report_category unless the review text independently passes a valid category gate.',
            'Evidence snippets must be exact review quotes or clear metadata facts. Do not output internal topic labels. If no clear policy evidence exists, use "No clear Google policy evidence found."',
            'When status is not_reportable, insufficient_evidence, or needs_human_review without a matching category, use null for google_report_category and suggested_report_note.',
            'Only create suggested_report_note for possibly_reportable or likely_reportable reviews with a non-null google_report_category and useful evidence. Use: “This review appears to match Google’s [Category] report category because it contains: ‘exact evidence phrase’. Please review under that category.”',
            'Only recommend Report now or Inspect before reporting when a deterministic category gate would pass.',
            'Do not include raw provider payloads, profile URLs, images, prompts, secrets, or API keys.',
            'Do not use reportability status as customer-service, legal, safety, or reputation-risk triage.',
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
    private function logGeneration(Review $review, float $startedAt, string $model, ?int $maxOutputTokens, string $reasoningEffort, bool $success, ?string $failureReason = null, ?array $payload = null): void
    {
        $context = [
            'feature' => 'review_reportability',
            'provider' => 'openai',
            'model' => $model,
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
