<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class OpenAiReviewReplyGenerator implements ReviewReplyGeneratorInterface
{
    public function __construct(
        private OpenAiReviewReplyDiagnostics $diagnostics,
    ) {}

    public function providerSlug(): string
    {
        return 'openai_v2';
    }

    public function isConfigured(): bool
    {
        return filled($this->diagnostics->apiKey())
            && filled($this->diagnostics->model());
    }

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('OpenAI review reply generation is not configured.');
        }

        $startedAt = microtime(true);
        $model = (string) $this->diagnostics->model();
        $promptVersion = (string) config('services.greplio.ai_reply_prompt_version', 'v1');

        try {
            $response = Http::withToken((string) $this->diagnostics->apiKey())
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->post($this->diagnostics->endpoint('/responses'), [
                    'model' => $model,
                    'instructions' => $this->systemPrompt(),
                    'input' => $this->userPrompt($input),
                    'max_output_tokens' => $this->maxOutputTokens(),
                ]);

            $payload = $response->json();
            $payload = is_array($payload) ? $payload : null;

            if ($response->failed()) {
                $diagnostics = $this->diagnostics->failureDiagnostics($response->status(), $payload);
                $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics);

                throw new OpenAiReviewReplyGenerationException(
                    fallbackReason: $diagnostics['failure_reason'],
                    status: $diagnostics['status'],
                    errorCode: $diagnostics['error_code'],
                    errorType: $diagnostics['error_type'],
                    safeMessage: $diagnostics['safe_message'],
                );
            }
        } catch (ConnectionException $exception) {
            $diagnostics = $this->diagnostics->exceptionDiagnostics($exception);
            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics);

            throw new OpenAiReviewReplyGenerationException(
                fallbackReason: $diagnostics['failure_reason'],
                status: null,
                errorCode: null,
                errorType: null,
                safeMessage: $diagnostics['safe_message'],
            );
        } catch (Throwable $exception) {
            if ($exception instanceof OpenAiReviewReplyGenerationException) {
                throw $exception;
            }

            $diagnostics = $this->diagnostics->exceptionDiagnostics($exception);
            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics);

            throw new OpenAiReviewReplyGenerationException(
                fallbackReason: $diagnostics['failure_reason'],
                status: null,
                errorCode: null,
                errorType: null,
                safeMessage: $diagnostics['safe_message'],
            );
        }

        $payload = $response->json();

        if ($this->responseIsIncomplete(is_array($payload) ? $payload : null)) {
            $responseShape = $this->responseShapeDiagnostics(is_array($payload) ? $payload : null);
            $failureReason = $this->incompleteFailureReason($responseShape['incomplete_reason'] ?? null);
            $diagnostics = [
                'failure_reason' => $failureReason,
                'status' => $response->status(),
                'error_code' => null,
                'error_type' => null,
                'safe_message' => 'OpenAI returned an incomplete response.',
                'response_shape' => $responseShape,
            ];
            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics);

            throw new OpenAiReviewReplyGenerationException(
                fallbackReason: $failureReason,
                status: $response->status(),
                errorCode: null,
                errorType: null,
                safeMessage: $diagnostics['safe_message'],
                responseShape: $responseShape,
            );
        }

        $draftText = $this->extractDraftText(is_array($payload) ? $payload : null);

        if ($draftText === '') {
            $responseShape = $this->responseShapeDiagnostics(is_array($payload) ? $payload : null);
            $diagnostics = [
                'failure_reason' => 'openai_empty_response',
                'status' => $response->status(),
                'error_code' => null,
                'error_type' => null,
                'safe_message' => 'OpenAI returned an empty text response.',
                'response_shape' => $responseShape,
            ];
            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics);

            throw new OpenAiReviewReplyGenerationException(
                fallbackReason: 'openai_empty_response',
                status: $response->status(),
                errorCode: null,
                errorType: null,
                safeMessage: $diagnostics['safe_message'],
                responseShape: $responseShape,
            );
        }

        Log::info('AI review reply draft generated.', $this->logContext($input, $model, $promptVersion, $startedAt, [
            'success' => true,
        ]));

        return new ReviewReplyGenerationResult(
            draftText: $draftText,
            provider: $this->providerSlug(),
            model: $model,
            promptVersion: $promptVersion,
            safetyFlags: $input->requiresApproval ? ['requires_manual_approval'] : [],
            metadata: [
                'max_length' => (int) config('services.greplio.ai_reply_max_length', 900),
                'api' => 'responses',
                'max_output_tokens' => $this->maxOutputTokens(),
            ],
        );
    }

    private function systemPrompt(): string
    {
        $maxLength = (int) config('services.greplio.ai_reply_max_length', 900);

        return implode("\n", [
            'You write public replies to Google reviews for a multi-location business.',
            "Write exactly one concise public reply under {$maxLength} characters in plain text only.",
            'Grounding rules:',
            '- Only mention specific details that appear in the provided review text, original review text, grounded_review_terms, or normalized business categories.',
            '- safe_business_terms may be used only as generic business or location context.',
            '- If a detail is not in the allowed terms or review text, do not mention it.',
            '- Do not invent amenities, products, services, drinks, food, music, staff names, offers, discounts, events, awards, or locations.',
            'Local SEO guidelines:',
            '- Use at most 1-2 relevant SEO terms naturally.',
            '- Prefer grounded_review_terms over generic business terms.',
            '- Mention business or location name only if it sounds natural.',
            '- Mention city or local area only if it sounds natural.',
            '- Do not repeat keywords, list keywords, use hashtags, sound like marketing copy, sound promotional, or keyword-stuff.',
            '- Do not mention SEO or internal SEO strategy.',
            'Safety guidelines:',
            'Do not mention AI, internal risk scores, risk levels, sentiment labels, prompts, or internal analysis.',
            'Do not invent facts. Do not offer refunds, compensation, guarantees, legal admissions, medical advice, legal advice, or admissions of fault.',
            'Do not include hashtags or URLs.',
            'Do not ask for private personal data publicly.',
            'For high-risk safety, legal, discrimination, or health concerns, use cautious de-escalation language and suggest the appropriate team or channel review it.',
            'For positive reviews, thank the reviewer and mention safe praised topics when provided.',
            'For negative reviews, acknowledge the feedback and apologize for the experience without admitting liability.',
            'Tone guidelines:',
            'Sound like a real human business owner or manager wrote it.',
            'Keep it warm, concise, conversational, and specific only when grounded.',
        ]);
    }

    private function maxOutputTokens(): int
    {
        $maxLength = max(1, (int) config('services.greplio.ai_reply_max_length', 900));

        return max(500, min(1500, (int) ceil($maxLength / 2)));
    }

    private function userPrompt(ReviewReplyGenerationInput $input): string
    {
        return json_encode([
            'task' => 'Generate one public review reply draft.',
            'safe_input' => $input->toArray(),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function extractDraftText(?array $payload): string
    {
        $outputText = data_get($payload, 'output_text');

        if (is_string($outputText) && trim($outputText) !== '') {
            return trim($outputText);
        }

        $contentText = data_get($payload, 'output.0.content.0.text');

        if (is_string($contentText) && trim($contentText) !== '') {
            return trim($contentText);
        }

        foreach ((array) data_get($payload, 'output', []) as $output) {
            foreach ((array) data_get($output, 'content', []) as $content) {
                $text = $this->extractContentText($content);

                if ($text !== '') {
                    return $text;
                }
            }

            $messageContent = data_get($output, 'message.content');

            if (is_string($messageContent) && trim($messageContent) !== '') {
                return trim($messageContent);
            }

            foreach ((array) $messageContent as $content) {
                $text = $this->extractContentText($content);

                if ($text !== '') {
                    return $text;
                }
            }
        }

        $chatCompletionText = data_get($payload, 'choices.0.message.content');

        if (is_string($chatCompletionText) && trim($chatCompletionText) !== '') {
            return trim($chatCompletionText);
        }

        foreach ((array) $chatCompletionText as $content) {
            $text = $this->extractContentText($content);

            if ($text !== '') {
                return $text;
            }
        }

        $messageContent = data_get($payload, 'message.content');

        if (is_string($messageContent) && trim($messageContent) !== '') {
            return trim($messageContent);
        }

        foreach ((array) $messageContent as $content) {
            $text = $this->extractContentText($content);

            if ($text !== '') {
                return $text;
            }
        }

        $completionText = data_get($payload, 'choices.0.text');

        if (is_string($completionText) && trim($completionText) !== '') {
            return trim($completionText);
        }

        return '';
    }

    private function extractContentText(mixed $content): string
    {
        if (is_string($content) && trim($content) !== '') {
            return trim($content);
        }

        if (! is_array($content)) {
            return '';
        }

        foreach (['text', 'content', 'value'] as $key) {
            $value = data_get($content, $key);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }

            if (is_array($value)) {
                $nestedText = data_get($value, 'value');

                if (is_string($nestedText) && trim($nestedText) !== '') {
                    return trim($nestedText);
                }
            }
        }

        $textValue = data_get($content, 'text.value');

        return is_string($textValue) && trim($textValue) !== '' ? trim($textValue) : '';
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array{response_has_output: bool, output_item_count: int, content_item_count: int, content_types: array<int, string>, status: ?string, incomplete_reason: ?string, finish_reason: ?string}
     */
    private function responseShapeDiagnostics(?array $payload): array
    {
        $output = data_get($payload, 'output', []);
        $outputItems = is_array($output) ? array_values($output) : [];
        $contentItemCount = 0;
        $contentTypes = [];

        foreach ($outputItems as $outputItem) {
            if (! is_array($outputItem)) {
                continue;
            }

            $contentItems = data_get($outputItem, 'content', []);
            $contentItems = is_array($contentItems) ? array_values($contentItems) : [];
            $contentItemCount += count($contentItems);

            foreach ($contentItems as $contentItem) {
                $type = is_array($contentItem) ? data_get($contentItem, 'type') : null;

                if (is_string($type) && filled($type)) {
                    $contentTypes[] = $this->diagnostics->safeErrorCode($type);
                }
            }
        }

        return [
            'response_has_output' => count($outputItems) > 0 || filled(data_get($payload, 'output_text')),
            'output_item_count' => count($outputItems),
            'content_item_count' => $contentItemCount,
            'content_types' => array_values(array_unique($contentTypes)),
            'status' => is_string(data_get($payload, 'status')) ? $this->diagnostics->safeErrorCode((string) data_get($payload, 'status')) : null,
            'incomplete_reason' => is_string(data_get($payload, 'incomplete_details.reason')) ? $this->diagnostics->safeErrorCode((string) data_get($payload, 'incomplete_details.reason')) : null,
            'finish_reason' => is_string(data_get($payload, 'finish_reason')) ? $this->diagnostics->safeErrorCode((string) data_get($payload, 'finish_reason')) : null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function responseIsIncomplete(?array $payload): bool
    {
        return data_get($payload, 'status') === 'incomplete';
    }

    private function incompleteFailureReason(?string $incompleteReason): string
    {
        return match ($incompleteReason) {
            'max_output_tokens' => 'openai_incomplete_max_output_tokens',
            'content_filter' => 'openai_incomplete_content_filter',
            default => 'openai_incomplete',
        };
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function logContext(ReviewReplyGenerationInput $input, string $model, string $promptVersion, float $startedAt, array $extra = []): array
    {
        return array_merge([
            'provider' => $this->providerSlug(),
            'model' => $model,
            'tenant_id' => $input->tenantId,
            'location_id' => $input->locationId,
            'review_id' => $input->reviewId,
            'risk_level' => $input->riskLevel,
            'prompt_version' => $promptVersion,
            'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ], $extra);
    }

    /**
     * @param  array{failure_reason: string, status: ?int, error_code: ?string, error_type?: ?string, safe_message: ?string, response_shape?: ?array<string, mixed>}  $diagnostics
     */
    private function logFailure(ReviewReplyGenerationInput $input, string $model, string $promptVersion, float $startedAt, array $diagnostics): void
    {
        Log::warning('AI review reply draft generation failed.', $this->logContext($input, $model, $promptVersion, $startedAt, [
            'success' => false,
            'failure_reason' => $diagnostics['failure_reason'],
            'status' => $diagnostics['status'],
            'error_code' => $diagnostics['error_code'],
            'error_type' => $diagnostics['error_type'] ?? null,
            'safe_message' => $diagnostics['safe_message'],
            'response_shape' => $diagnostics['response_shape'] ?? null,
        ]));
    }
}
