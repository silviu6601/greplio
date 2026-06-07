<?php

namespace App\Services\Greplio\ReviewReportability;

use App\Models\Review;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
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
                        'prompt_version' => (string) ($context['prompt_version'] ?? 'v1'),
                    ], JSON_THROW_ON_ERROR),
                    'max_output_tokens' => 1600,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException('openai_reportability_network_error');
        } catch (Throwable) {
            throw new RuntimeException('openai_reportability_request_failed');
        }

        $payload = $response->json();
        $payload = is_array($payload) ? $payload : null;

        if ($response->failed()) {
            throw new RuntimeException('openai_reportability_http_'.$response->status());
        }

        $json = $this->extractText($payload);
        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            throw new RuntimeException('openai_reportability_invalid_json');
        }

        $decoded['metadata'] = array_merge((array) ($decoded['metadata'] ?? []), [
            'analyzer' => 'openai_v1',
            'model' => $this->model(),
        ]);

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

    private function endpoint(string $path): string
    {
        return rtrim((string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1'), '/').$path;
    }

    private function instructions(): string
    {
        return implode("\n", [
            'Return only strict JSON with keys: status, recommended_policy_category, confidence_score, confidence_level, evidence_snippets, matched_signals, missing_evidence, recommended_google_reason, suggested_report_note, suggested_public_response, owner_action_checklist, disclaimer.',
            'Use only the safe_review_context and safe_policy_summaries.',
            'Do not claim Google will remove the review.',
            'Do not recommend reporting a review only because it is negative.',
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
            'review_text' => Str::limit((string) $review->review_text, 3000, ''),
            'original_review_text' => Str::limit((string) $review->original_review_text, 3000, ''),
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
}
