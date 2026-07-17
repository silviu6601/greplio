<?php

namespace App\Services\Greplio\ReviewReplies;

use App\Services\Greplio\ReviewReplies\Contracts\ReviewReplyGeneratorInterface;
use App\Services\Greplio\ReviewReplies\V2\ReviewReplyPromptBuilderV2;
use App\Services\Greplio\ReviewReplies\V2\ReviewReplyStrategyV2;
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
        private ReviewReplyPromptBuilderV2 $promptBuilder,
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
        $strategy = $this->buildStrategy($input);

        $prompt = $this->promptBuilder->systemPrompt($input, $strategy);

        if (filled($input->rewriteInstruction)) {
            $prompt .= "\n\nCorrection task: {$input->rewriteInstruction}";
        }

        return $prompt;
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

    private function buildStrategy(ReviewReplyGenerationInput $input): ReviewReplyStrategyV2
    {
        // This builder has no Review model access, so we construct strategy from input fields only.
        $rating = (int) ($input->rating ?? 0);
        $hasText = filled($input->textUsedForReply ?: $input->reviewText);
        $positiveHighlights = $input->reviewTextHighlights['positive'] ?? [];
        $improvementHighlights = $input->reviewTextHighlights['improvement'] ?? [];
        $hasThirdPartyOrViral = $input->requiresHumanEscalation
            && $input->escalationReason !== null
            && str_contains((string) $input->escalationReason, 'third_party');

        if (! $hasText) {
            $intent = $rating >= 4
                ? ReviewReplyStrategyV2::INTENT_RATING_ONLY_POSITIVE
                : ReviewReplyStrategyV2::INTENT_RATING_ONLY_CONCERN;

            return new ReviewReplyStrategyV2(
                intent: $intent,
                isRatingOnly: true,
                isNegative: $rating <= 3,
                isMixed: false,
                isPositive: $rating >= 4,
                safePositiveHighlights: $this->safePositiveAspectLabels($input->reviewAspects),
                broadIssueCategories: $rating <= 2 ? $this->improvementAspectLabels($input->reviewAspects) : [],
                riskFlags: $input->riskLevel !== null && in_array($input->riskLevel, ['high', 'critical'], true) ? [$input->riskLevel.'_risk'] : [],
                hasThirdPartyOrViral: false,
            );
        }

        if ($hasThirdPartyOrViral) {
            return new ReviewReplyStrategyV2(
                intent: $rating <= 2 ? ReviewReplyStrategyV2::INTENT_SERIOUS_HOLDING : ReviewReplyStrategyV2::INTENT_NEGATIVE_RESOLUTION,
                isRatingOnly: false,
                isNegative: true,
                isMixed: false,
                isPositive: false,
                safePositiveHighlights: [],
                broadIssueCategories: $this->complaintCategoryLabels($input),
                riskFlags: $input->riskLevel !== null && in_array($input->riskLevel, ['high', 'critical'], true) ? [$input->riskLevel.'_risk'] : [],
                hasThirdPartyOrViral: true,
            );
        }

        if ($rating <= 3) {
            return new ReviewReplyStrategyV2(
                intent: ReviewReplyStrategyV2::INTENT_NEGATIVE_RESOLUTION,
                isRatingOnly: false,
                isNegative: true,
                isMixed: false,
                isPositive: false,
                safePositiveHighlights: $this->safePositiveAspectLabels($input->reviewAspects),
                broadIssueCategories: $this->complaintCategoryLabels($input),
                riskFlags: $input->riskLevel !== null && in_array($input->riskLevel, ['high', 'critical'], true) ? [$input->riskLevel.'_risk'] : [],
                hasThirdPartyOrViral: false,
            );
        }

        $sentiment = $input->sentiment ?? '';
        $hasComplaints = ! empty($input->complaintCategories) || $improvementHighlights !== [];
        $hasPraise = ! empty($input->praiseCategories) || $positiveHighlights !== [];
        $isMixed = $sentiment === 'mixed' || ($hasComplaints && $hasPraise);

        if ($isMixed) {
            return new ReviewReplyStrategyV2(
                intent: ReviewReplyStrategyV2::INTENT_MIXED_ACCOUNTABILITY,
                isRatingOnly: false,
                isNegative: false,
                isMixed: true,
                isPositive: false,
                safePositiveHighlights: $this->mergePositiveHighlights($input->reviewAspects, $positiveHighlights),
                broadIssueCategories: $this->complaintCategoryLabels($input),
                riskFlags: [],
                hasThirdPartyOrViral: false,
            );
        }

        return new ReviewReplyStrategyV2(
            intent: ReviewReplyStrategyV2::INTENT_POSITIVE_THANKS,
            isRatingOnly: false,
            isNegative: false,
            isMixed: false,
            isPositive: true,
            safePositiveHighlights: $this->mergePositiveHighlights($input->reviewAspects, $positiveHighlights),
            broadIssueCategories: [],
            riskFlags: [],
            hasThirdPartyOrViral: false,
        );
    }

    /**
     * @param  array<int, array{label: string, value: int|string}>  $aspects
     * @return array<int, string>
     */
    private function safePositiveAspectLabels(array $aspects): array
    {
        $labels = [];
        foreach ($aspects as $aspect) {
            $value = is_numeric($aspect['value'] ?? null) ? (int) $aspect['value'] : 0;
            $label = is_string($aspect['label'] ?? null) ? trim((string) $aspect['label']) : '';
            if ($label !== '' && $value >= 4) {
                $labels[] = $label;
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * @param  array<int, array{label: string, value: int|string}>  $aspects
     * @return array<int, string>
     */
    private function improvementAspectLabels(array $aspects): array
    {
        $labels = [];
        foreach ($aspects as $aspect) {
            $value = is_numeric($aspect['value'] ?? null) ? (int) $aspect['value'] : 0;
            $label = is_string($aspect['label'] ?? null) ? trim((string) $aspect['label']) : '';
            if ($label !== '' && $value <= 3) {
                $labels[] = $label;
            }
        }

        return array_values(array_unique($labels));
    }

    /**
     * @return array<int, string>
     */
    private function complaintCategoryLabels(ReviewReplyGenerationInput $input): array
    {
        return array_values(array_unique(array_map(
            fn (string $c): string => str_replace('_', ' ', $c),
            $input->complaintCategories,
        )));
    }

    /**
     * @param  array<int, array{label: string, value: int|string}>  $aspects
     * @param  array<int, string>  $textHighlights
     * @return array<int, string>
     */
    private function mergePositiveHighlights(array $aspects, array $textHighlights): array
    {
        return array_values(array_unique(array_merge(
            $this->safePositiveAspectLabels($aspects),
            $textHighlights,
        )));
    }

    private function userPrompt(ReviewReplyGenerationInput $input): string
    {
        $strategy = $this->buildStrategy($input);

        return $this->promptBuilder->userPrompt($input, $strategy);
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
