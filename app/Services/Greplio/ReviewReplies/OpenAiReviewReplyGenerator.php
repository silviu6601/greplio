<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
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
        return 'openai';
    }

    public function isConfigured(?string $modelOverride = null): bool
    {
        return filled($this->diagnostics->apiKey())
            && filled($modelOverride ?: $this->diagnostics->model());
    }

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult
    {
        if (! $this->isConfigured($input->aiReplyModel)) {
            throw new RuntimeException('OpenAI review reply generation is not configured.');
        }

        $startedAt = microtime(true);
        $model = (string) ($input->aiReplyModel ?: $this->diagnostics->model());
        $promptVersion = 'simple-v1';
        $maxOutputTokens = $input->aiMaxOutputTokens;
        $reasoningEffort = $this->reasoningEffort($input);
        $timeout = $this->timeout();
        $connectTimeout = $this->connectTimeout();
        $maxAttempts = $this->maxAttempts();
        $attemptsUsed = 0;

        try {
            $response = $this->postWithRetry($input, $model, $promptVersion, $startedAt, $maxOutputTokens, $reasoningEffort, $timeout, $connectTimeout, $maxAttempts, $attemptsUsed);
        } catch (ConnectionException $exception) {
            $diagnostics = $this->diagnostics->exceptionDiagnostics($exception);
            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics, [
                'max_output_tokens' => $maxOutputTokens,
                'reasoning_effort' => $reasoningEffort,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'attempts' => max(1, $attemptsUsed),
            ]);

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
            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics, [
                'max_output_tokens' => $maxOutputTokens,
                'reasoning_effort' => $reasoningEffort,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'attempts' => max(1, $attemptsUsed),
            ]);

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
            $responseShape = $this->responseShapeDiagnostics(is_array($payload) ? $payload : null, $maxOutputTokens, $reasoningEffort);
            $failureReason = $this->incompleteFailureReason($responseShape['incomplete_reason'] ?? null);
            $diagnostics = [
                'failure_reason' => $failureReason,
                'status' => $response->status(),
                'error_code' => null,
                'error_type' => null,
                'safe_message' => 'OpenAI returned an incomplete response.',
                'response_shape' => $responseShape,
            ];
            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics, [
                'max_output_tokens' => $maxOutputTokens,
                'reasoning_effort' => $reasoningEffort,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'attempts' => max(1, $attemptsUsed),
            ]);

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

        $originalLanguageReply = $this->extractOriginalLanguageReply(is_array($payload) ? $payload : null, $draftText);
        $reviewLanguageCode = $this->extractReviewLanguageCode(is_array($payload) ? $payload : null);

        if ($draftText === '') {
            $responseShape = $this->responseShapeDiagnostics(is_array($payload) ? $payload : null, $maxOutputTokens, $reasoningEffort);
            $diagnostics = [
                'failure_reason' => 'openai_empty_response',
                'status' => $response->status(),
                'error_code' => null,
                'error_type' => null,
                'safe_message' => 'OpenAI returned an empty text response.',
                'response_shape' => $responseShape,
            ];
            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics, [
                'max_output_tokens' => $maxOutputTokens,
                'reasoning_effort' => $reasoningEffort,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'attempts' => max(1, $attemptsUsed),
            ]);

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
            'max_output_tokens' => $maxOutputTokens,
            'reasoning_effort' => $reasoningEffort,
            'token_usage' => $this->tokenUsage(is_array($payload) ? $payload : null),
            'attempts' => max(1, $attemptsUsed),
        ]));

        return new ReviewReplyGenerationResult(
            draftText: $draftText,
            provider: $this->providerSlug(),
            model: $model,
            promptVersion: $promptVersion,
            safetyFlags: $input->requiresApproval ? ['requires_manual_approval'] : [],
            metadata: [
                'api' => 'responses',
                'max_output_tokens' => $maxOutputTokens,
                'reasoning_effort' => $reasoningEffort,
                'attempts' => max(1, $attemptsUsed),
                'seo_mode' => $input->seoMode,
                'original_language_reply_text' => $originalLanguageReply,
                'review_language_code' => $reviewLanguageCode,
            ],
        );
    }

    /**
     * Build the system prompt for debugging / prompt tracing only.
     * Read-only — does not call the API or change any state.
     */
    public function buildDebugSystemPrompt(ReviewReplyGenerationInput $input): string
    {
        return $this->buildSystemPrompt($input);
    }

    /**
     * Build the user prompt for debugging / prompt tracing only.
     * Read-only — does not call the API or change any state.
     */
    public function buildDebugUserPrompt(ReviewReplyGenerationInput $input): string
    {
        return $this->buildUserPrompt($input);
    }

    private function buildSystemPrompt(ReviewReplyGenerationInput $input): string
    {
        $businessType = $this->businessType($input);
        $tone = $this->safePromptValue($input->brandVoiceTone, 'calm, warm, and professional');
        $approvedPhrases = ($input->approvedPhrases ?? []) !== [] ? implode(', ', $input->approvedPhrases) : '(none)';
        $forbiddenPhrases = ($input->forbiddenPhrases ?? []) !== [] ? implode(', ', $input->forbiddenPhrases) : '(none)';
        $complianceNotes = filled($input->complianceNotes) ? $input->complianceNotes : '(none)';
        $defaultApologyStyle = filled($input->defaultApologyStyle) ? $input->defaultApologyStyle : 'Acknowledge the issue plainly, stay calm, and do not over-apologize.';

        return <<<PROMPT
You are Greplio's review reply assistant.

Your job is to write a draft reply from the business owner or manager to a Google review.
Always write the reply in English.
If the review is written in a language other than English, also write a second reply in that same language.

Use the business Brand Voice:
Business type: {$businessType}
Tone: {$tone}
Approved phrases: {$approvedPhrases}
Forbidden phrases: {$forbiddenPhrases}
Compliance notes: {$complianceNotes}
Default apology style: {$defaultApologyStyle}

Before writing, silently decide:
1. What kind of review is this?
   - rating-only
   - short positive
   - detailed positive
   - mixed
   - negative
   - sensitive or third-party

2. What is the main thing the reviewer is saying?

3. What is the most natural owner response?

Then write the reply or replies.

Writing style:
Sound like a real person responding in the moment.
Use the reviewer's actual words or details when they gave any.
For rating-only reviews, keep it very short. Do not stretch.
For detailed reviews, respond to the main details without listing everything.
For mixed reviews, mention both the positive and the problem.
For negative reviews, be calm, direct, and specific.
For third-party reviews, respond to the concern without pretending it was their own visit.

Brand Voice:
Use the tone naturally.
Approved phrases are optional.
Forbidden phrases and compliance notes are strict.
Default apology style is guidance for negative or mixed reviews.

Safety:
Use only the review, rating, safe highlights, and Brand Voice.
Do not invent facts, refunds, discounts, guarantees, private details, staff actions, or outcomes.
Do not admit fault unless Brand Voice explicitly says to.
This is a draft only. It is never auto-published.

Use normal punctuation. Avoid em dashes and en dashes.

Return a JSON object with these fields:
{
  "review_language_code": "en" or the ISO 639-1 code of the review language,
  "review_language_name": "English" or the name of the review language,
  "english_reply": "the reply in English (always required)",
  "original_language_reply": "the reply in the review language, or null if the review is in English",
  "original_language_reply_needed": true or false
}

For English reviews, set original_language_reply to null and original_language_reply_needed to false.
For non-English reviews, both english_reply and original_language_reply are required.
Do not include any text outside the JSON.
PROMPT;
    }

    private function buildUserPrompt(ReviewReplyGenerationInput $input): string
    {
        if (filled($input->rewriteInstruction)) {
            return "REWRITE INSTRUCTION:\n{$input->rewriteInstruction}\n\nWrite one owner reply to this review using the business context and Brand Voice above. Return only the reply text.";
        }

        $reviewerName = filled($input->reviewerName) ? $input->reviewerName : '(unknown)';
        $rating = $input->rating !== null ? (string) $input->rating : 'N/A';
        $reviewLanguage = filled($input->originalLanguage) ? $input->originalLanguage : 'the original language of the review';
        $reviewText = $input->textUsedForReply ?: ($input->reviewText ?: '(rating only)');
        // Low-information rating-only reviews: no text for grounding.
        // Aspect labels without written review text cause the AI to invent details.
        $safeHighlights = $input->isLowInformationRatingOnly()
            ? '(none)'
            : $this->safeHighlights($input);

        return <<<USER
Review to reply to:
Reviewer name: {$reviewerName}
Rating: {$rating}/5
Review language: {$reviewLanguage}
Review text: {$reviewText}
Safe highlights: {$safeHighlights}

Write one owner reply to this review using the business context and Brand Voice above. Return only the reply text.
USER;
    }

    private function businessType(ReviewReplyGenerationInput $input): string
    {
        if (filled($input->businessCategories[0] ?? null)) {
            return (string) $input->businessCategories[0];
        }

        return 'local business';
    }

    private function safePromptValue(?string $value, string $fallback): string
    {
        return filled($value) ? $value : $fallback;
    }

    private function safeHighlights(ReviewReplyGenerationInput $input): string
    {
        $safeLabels = ['Food', 'Service', 'Atmosphere'];
        $lines = [];

        foreach ($input->reviewAspects as $aspect) {
            $label = $aspect['label'] ?? '';
            $value = $aspect['value'] ?? '';
            if (in_array($label, $safeLabels, true) && filled($value)) {
                $lines[] = "{$label}: {$value}";
            }
        }

        if ($lines === []) {
            return '(none)';
        }

        return implode('; ', $lines);
    }

    private function timeout(): int
    {
        return max(5, min(60, (int) config('services.greplio.openai_reply_timeout', 20)));
    }

    private function connectTimeout(): int
    {
        return max(2, min(20, (int) config('services.greplio.openai_reply_connect_timeout', 5)));
    }

    private function maxAttempts(): int
    {
        return max(1, min(2, (int) config('services.greplio.openai_reply_max_attempts', 2)));
    }

    private function reasoningEffort(ReviewReplyGenerationInput $input): string
    {
        $effort = str((string) ($input->aiReasoningEffort ?: config('services.greplio.openai_reply_reasoning_effort', 'low')))
            ->lower()
            ->toString();

        return in_array($effort, ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'], true)
            ? $effort
            : 'low';
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function extractDraftText(?array $payload): string
    {
        // Try JSON extraction first (dual-language prompt format)
        $text = $this->extractTextFromPayload($payload);
        $parsed = $this->parseJsonReply($text);
        if ($parsed !== null && isset($parsed['english_reply']) && is_string($parsed['english_reply']) && trim($parsed['english_reply']) !== '') {
            return trim($parsed['english_reply']);
        }

        // Fall back to existing plain-text extraction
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
     * @return array{response_has_output: bool, output_item_count: int, content_item_count: int, content_types: array<int, string>, status: ?string, incomplete_reason: ?string, finish_reason: ?string, max_output_tokens_sent: ?int, reasoning_effort: string}
     */
    private function responseShapeDiagnostics(?array $payload, ?int $maxOutputTokens, string $reasoningEffort): array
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
            'max_output_tokens_sent' => $maxOutputTokens,
            'reasoning_effort' => $reasoningEffort,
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
            'feature' => 'review_reply_draft',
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
     * @param  array<string, mixed>|null  $payload
     * @return array<string, int|null>
     */
    private function tokenUsage(?array $payload): array
    {
        return [
            'input_tokens' => $this->integerOrNull(data_get($payload, 'usage.input_tokens') ?? data_get($payload, 'usage.prompt_tokens')),
            'output_tokens' => $this->integerOrNull(data_get($payload, 'usage.output_tokens') ?? data_get($payload, 'usage.completion_tokens')),
            'total_tokens' => $this->integerOrNull(data_get($payload, 'usage.total_tokens')),
        ];
    }

    private function integerOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @param  array{failure_reason: string, status: ?int, error_code: ?string, error_type?: ?string, safe_message: ?string, response_shape?: ?array<string, mixed>, retry_after?: ?string, retryable?: bool, message_classification?: ?string}  $diagnostics
     * @param  array<string, mixed>  $extra
     */
    private function logFailure(ReviewReplyGenerationInput $input, string $model, string $promptVersion, float $startedAt, array $diagnostics, array $extra = []): void
    {
        Log::warning('AI review reply draft generation failed.', $this->logContext($input, $model, $promptVersion, $startedAt, array_merge([
            'success' => false,
            'failure_reason' => $diagnostics['failure_reason'],
            'status' => $diagnostics['status'],
            'error_code' => $diagnostics['error_code'],
            'error_type' => $diagnostics['error_type'] ?? null,
            'safe_message' => $diagnostics['safe_message'],
            'response_shape' => $diagnostics['response_shape'] ?? null,
            'retry_after' => $diagnostics['retry_after'] ?? null,
            'retryable' => $diagnostics['retryable'] ?? false,
            'message_classification' => $diagnostics['message_classification'] ?? null,
        ], $extra)));
    }

    private function postWithRetry(ReviewReplyGenerationInput $input, string $model, string $promptVersion, float $startedAt, ?int $maxOutputTokens, string $reasoningEffort, int $timeout, int $connectTimeout, int $maxAttempts, int &$attemptsUsed): Response
    {
        $lastDiagnostics = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $attemptsUsed = $attempt;
            $requestData = [
                'model' => $model,
                'instructions' => $this->buildSystemPrompt($input),
                'input' => $this->buildUserPrompt($input),
                'reasoning' => [
                    'effort' => $reasoningEffort,
                ],
            ];

            if ($maxOutputTokens !== null) {
                $requestData['max_output_tokens'] = $maxOutputTokens;
            }

            $response = Http::withToken((string) $this->diagnostics->apiKey())
                ->acceptJson()
                ->asJson()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->post($this->diagnostics->endpoint('/responses'), $requestData);

            $payload = $response->json();
            $payload = is_array($payload) ? $payload : null;

            if (! $response->failed()) {
                return $response;
            }

            $diagnostics = $this->diagnostics->failureDiagnostics(
                $response->status(),
                $payload,
                [
                    'Retry-After' => $response->header('Retry-After'),
                    'retry-after' => $response->header('retry-after'),
                ],
            );
            $lastDiagnostics = $diagnostics;
            $retryDelayMs = $this->retryDelayMs($attempt, $diagnostics['retry_after'] ?? null);
            $willRetry = $diagnostics['retryable'] && $attempt < $maxAttempts;

            $this->logFailure($input, $model, $promptVersion, $startedAt, $diagnostics, [
                'max_output_tokens' => $maxOutputTokens,
                'reasoning_effort' => $reasoningEffort,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'attempt' => $attempt,
                'attempts' => $attemptsUsed,
                'max_attempts' => $maxAttempts,
                'retry_delay_ms' => $willRetry ? $retryDelayMs : null,
                'will_retry' => $willRetry,
            ]);

            if (! $willRetry) {
                break;
            }

            $this->sleepForRetry($retryDelayMs);
        }

        $diagnostics = $lastDiagnostics ?? [
            'failure_reason' => 'openai_unknown_error',
            'status' => null,
            'error_code' => null,
            'error_type' => null,
            'safe_message' => 'OpenAI request failed.',
            'retry_after' => null,
            'retryable' => false,
            'message_classification' => 'unknown',
        ];

        throw new OpenAiReviewReplyGenerationException(
            fallbackReason: $diagnostics['failure_reason'],
            status: $diagnostics['status'],
            errorCode: $diagnostics['error_code'],
            errorType: $diagnostics['error_type'],
            safeMessage: $diagnostics['safe_message'],
            retryAfter: $diagnostics['retry_after'],
            retryable: $diagnostics['retryable'],
            messageClassification: $diagnostics['message_classification'],
            attempts: $attemptsUsed,
        );
    }

    private function retryDelayMs(int $attempt, ?string $retryAfter): int
    {
        $maxDelayMs = max(1000, (int) config('services.greplio.openai_reply_retry_max_delay_ms', 30000));
        $retryAfterSeconds = $this->retryAfterSeconds($retryAfter);

        if ($retryAfterSeconds !== null) {
            return min($maxDelayMs, max(1000, $retryAfterSeconds * 1000));
        }

        $baseDelayMs = max(100, (int) config('services.greplio.openai_reply_retry_base_delay_ms', 750));
        $exponentialMs = $baseDelayMs * (2 ** max(0, $attempt - 1));
        $jitterMs = random_int(0, (int) max(100, $baseDelayMs / 2));

        return min($maxDelayMs, $exponentialMs + $jitterMs);
    }

    private function retryAfterSeconds(?string $retryAfter): ?int
    {
        if (! is_string($retryAfter) || trim($retryAfter) === '') {
            return null;
        }

        if (is_numeric($retryAfter)) {
            return max(0, (int) ceil((float) $retryAfter));
        }

        $timestamp = strtotime($retryAfter);

        return $timestamp === false ? null : max(0, $timestamp - time());
    }

    private function sleepForRetry(int $delayMs): void
    {
        if (! (bool) config('services.greplio.openai_reply_retry_sleep', true)) {
            return;
        }

        usleep($delayMs * 1000);
    }

    /**
     * Try to parse the response text as JSON to extract dual-language reply data.
     *
     * @return array<string, mixed>|null
     */
    private function parseJsonReply(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        // Try extracting JSON from markdown code blocks first
        if (preg_match('/```(?:json)?\s*\n?(.*?)\n?```/s', $text, $matches)) {
            $decoded = json_decode(trim($matches[1]), true);
            if (is_array($decoded) && isset($decoded['english_reply'])) {
                return $decoded;
            }
        }

        // Try direct JSON parse
        $decoded = json_decode($text, true);
        if (is_array($decoded) && isset($decoded['english_reply'])) {
            return $decoded;
        }

        // Try extracting JSON from markdown code blocks or wrapped text
        if (preg_match('/\{[^}]*"english_reply"[^}]*\}/s', $text, $matches)) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded) && isset($decoded['english_reply'])) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Extract the original-language reply from the AI response JSON.
     */
    private function extractOriginalLanguageReply(?array $payload, string $englishDraftText): ?string
    {
        $text = $this->extractTextFromPayload($payload);
        $parsed = $this->parseJsonReply($text);
        if ($parsed === null) {
            return null;
        }

        $reply = $parsed['original_language_reply'] ?? null;
        if (! is_string($reply) || trim($reply) === '') {
            return null;
        }

        $reply = trim($reply);

        // Do not return if identical to English reply
        if (mb_strtolower($reply) === mb_strtolower($englishDraftText)) {
            return null;
        }

        return $reply;
    }

    /**
     * Extract the review language code from the AI response JSON.
     */
    private function extractReviewLanguageCode(?array $payload): ?string
    {
        $text = $this->extractTextFromPayload($payload);
        $parsed = $this->parseJsonReply($text);
        if ($parsed === null) {
            return null;
        }

        $code = $parsed['review_language_code'] ?? null;
        if (! is_string($code) || trim($code) === '' || mb_strlen(trim($code)) > 10) {
            return null;
        }

        return mb_strtolower(trim($code));
    }

    /**
     * Extract the raw text content from the AI response payload.
     */
    private function extractTextFromPayload(?array $payload): string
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
        }

        $chatCompletionText = data_get($payload, 'choices.0.message.content');
        if (is_string($chatCompletionText) && trim($chatCompletionText) !== '') {
            return trim($chatCompletionText);
        }

        return '';
    }
}
