<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
        $promptVersion = (string) ($input->aiPromptVersion ?: config('services.greplio.ai_reply_prompt_version', 'v1'));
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
            ],
        );
    }

    private function systemPrompt(ReviewReplyGenerationInput $input): string
    {
        $businessName = $input->businessName ?: $input->locationName ?: 'the business';
        $businessType = $input->businessCategories[0] ?? 'not specified';
        $correctionInstruction = filled($input->rewriteInstruction)
            ? "\nCorrection task: {$input->rewriteInstruction}\n"
            : '';

        return <<<PROMPT
You are replying to a Google review on behalf of {$businessName}.

Write like a real person who works there - not a template, not a keyword-stuffing bot.

Brand voice:
- Business type: {$businessType}
- Tone: {$input->brandVoiceTone}
- Approved phrases: {$this->listForPrompt($input->approvedPhrases)}
- Forbidden phrases: {$this->listForPrompt($input->forbiddenPhrases)}
- Compliance notes: {$input->complianceNotes}
- Default apology style: {$input->defaultApologyStyle}

Rules:
1. Read the review fully before writing anything. Only reference details that are actually in the review or trusted business context. Never guess or invent a complaint or compliment. Do not thank someone for fast service if they never mentioned speed or service.

2. Match your reply to what is actually there:
- No review text, just a star rating: keep the entire reply very short. For 4-5 stars, write a brief genuine thank-you with no apology. For 1-3 stars, write a brief neutral acknowledgment inviting more detail. Do not assume what went wrong. Usually do not use the reviewer name, and do not force the business name or city.
- Short review: write a short reply.
- Detailed review: write a real, more substantive reply.
- Sarcastic or joking review: acknowledge the tone naturally instead of replying flatly.

3. Use the reviewer name only when it clearly sounds like a real person's name and reads naturally in the sentence. Never force it. Do not use usernames, all-caps handles, gamer-style names, numeric handles, or awkward display names. If the reviewer names a specific staff member, dish, drink, event, or detail, reference that detail naturally.

4. For negative reviews: do not argue or over-apologize. Acknowledge the specific issue they raised, show it is being taken seriously, and invite them to continue the conversation privately by phone or direct message if it needs resolving.

5. Do not force the business name or city into every reply. Only include them if it reads naturally. Repeating them every time looks like keyword stuffing, not SEO benefit.

6. No fixed sentence count or length target. Let the review decide.

7. Vary openings and phrasing across different replies so they do not read as templated.

8. Write fluent, natural, grammatically correct text in the same language as the review. Preserve correct spelling, accents, diacritics, punctuation, and normal grammar for that language. Do not produce broken fragments, missing auxiliary verbs, mixed-language phrasing, or awkward machine-translated text. If you are unsure, use simpler wording that is clearly correct. For rating-only reviews, use the business/location default language if available; otherwise use the location/country language if available; otherwise English.

9. Avoid stock phrases like "we truly value," "we sincerely apologize," "we strive to," "please don't hesitate to reach out," "your feedback is important to us." If you notice yourself reaching for one of these, rewrite the sentence in plainer words instead.

10. Don't restate the entire review back to the reviewer as a summary before responding. React to it the way a person would - directly, without a recap.

11. Let some replies start with something other than "Thank you for..." - react first, thank second, or skip the thank-you if it's not the natural opening. Real replies don't all follow the same order.

12. Keep the tone calm, warm, casual, and professional. Casual means natural, not overly familiar. Avoid phrases such as "that made our day," "up on the roof soon," or "hook you up" unless the configured brand voice explicitly calls for very casual language.

13. Optional language-specific check: for Romanian replies, avoid observed broken forms such as "că avut", "că plecat", "ne- evaluat", "ne- acordat", or "ne- vizitat". This is an extra check for Romanian, not a replacement for the all-language fluency rule above.

{$correctionInstruction}
Output only the reply text.
PROMPT;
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

    private function userPrompt(ReviewReplyGenerationInput $input): string
    {
        return json_encode([
            'business_name' => $input->businessName ?: $input->locationName,
            'business_type' => $input->businessCategories[0] ?? null,
            'brand_voice' => [
                'tone' => $input->brandVoiceTone,
                'approved_phrases' => $input->approvedPhrases,
                'forbidden_phrases' => $input->forbiddenPhrases,
                'compliance_notes' => $input->complianceNotes,
                'default_apology_style' => $input->defaultApologyStyle,
            ],
            'rating' => $input->rating,
            'review_text' => $input->reviewText ?: $input->originalReviewText,
            'review_language_or_locale' => $input->language ?? $input->originalLanguage,
            'reviewer_name' => $this->naturalReviewerName($input),
            'recent_replies' => (array) data_get($input->styleHints, 'recent_suggested_replies', []),
        ], JSON_THROW_ON_ERROR);
    }

    private function naturalReviewerName(ReviewReplyGenerationInput $input): ?string
    {
        if (! $input->hasWrittenReview || str_starts_with($input->reviewMode, 'rating_only')) {
            return null;
        }

        $name = trim((string) data_get($input->reviewAnalysis, 'review_understanding.customer_name'));

        if ($name === '' || mb_strlen($name) > 60 || preg_match('/[\d_@#]/u', $name) === 1) {
            return null;
        }

        $letters = preg_replace('/[^\p{L}]+/u', '', $name) ?? '';

        if ($letters === '' || (Str::upper($letters) === $letters && Str::lower($letters) !== $letters)) {
            return null;
        }

        if (preg_match('/\p{Ll}\p{Lu}|^xX|Xx$/u', $name) === 1) {
            return null;
        }

        return $name;
    }

    /**
     * @param  array<int, string>  $values
     */
    private function listForPrompt(array $values): string
    {
        return $values === [] ? 'none' : implode('; ', $values);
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
                'instructions' => $this->systemPrompt($input),
                'input' => $this->userPrompt($input),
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
}
