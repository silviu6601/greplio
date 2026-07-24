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
        $businessName = $input->businessName ?: $input->locationName ?: 'the business';

        $prompt = "You write public Google review reply suggestions for {$businessName}.
";
        $prompt .= 'Sound like a real manager: warm, calm, natural, and concise.
';
        $prompt .= 'Match the review language. Write natural, grammatically correct text in that language, using the correct accents, diacritics, punctuation, and script. If the review has no text, use the location/default language.
';
        $prompt .= "For Romanian, use ă, â, î, ș, ț and avoid broken forms like 'ne- acordat'.\n";
        $prompt .= 'Never invent visit details, staff names, dishes, services, or complaints. Use only the review text, star rating, and provided Google review aspects when available.
';

        if ($input->isRatingOnly) {
            $prompt .= 'This is a rating-only review with no text. Write a short, general reply based on the star rating.
';
            if ($input->reviewAspects !== []) {
                $prompt .= 'You may ONLY mention these safe semantic aspects if they are positive: Food, Service, Atmosphere. Never mention meal type, price, group size, wait time, parking, noise, or seating. Keep it broad and natural. Do not list every aspect.
';
            } else {
                $prompt .= 'Stay general. Do not mention food, service, atmosphere, visit, experience, meal, dinner, lunch, wait, parking, price, or any visit-specific details.
';
            }
            $prompt .= 'Do not say things like "We are glad you enjoyed" or "We are sorry the service fell short" because you do not know what happened.
';
            $prompt .= 'For 5-star: just thank them warmly. For 4-star: appreciative thank-you. For 3-star: thank-you + invite feedback. For 1-2 star: sorry to see low rating + invite more details.
';
            $prompt .= 'Vary your phrasing across reviews. Do not produce the exact same text for different reviews.
';
            $prompt .= 'For 5-star: write a short, warm thank-you that varies every time. Do not settle on one favorite phrase. Mix freely among patterns like: "Thanks for the 5 stars!", "Five stars — thank you, [name]!", "Short and sweet — thank you!", "Thank you for the wonderful rating.", "We appreciate you taking the time.", "Thanks so much for rating us." Never chain "we truly appreciate your support" into every reply — it reads as a template when repeated. For Romanian 5-star rating-only: alternate "Vă mulțumim pentru ratingul de 5 stele" with "Mulțumim pentru cele 5 stele!", "Cinci stele — vă mulțumim!", "Mulțumim mult pentru susținere!", "Vă mulțumim pentru apreciere!". Use different openings across reviews.
';
            $prompt .= 'For 4-star: appreciative thank-you with openness to future visits. For 3-star: thank-you + "we will keep working to improve." For 1-2 star: brief sorry + invite more details if they wish.
';
            $prompt .= 'Never mention sharing with the team, internal review, or operational follow-up for rating-only reviews.
';
            $prompt .= 'Never infer enjoyment or dissatisfaction from rating alone.
';
        } else {
            $prompt .= 'For positive reviews, thank them naturally and mention only details from the review.
';
            $prompt .= 'For negative reviews, apologize for the experience, acknowledge broadly, and stay non-defensive.'.(filled($input->defaultApologyStyle) ? ' When apologizing, '.lcfirst($input->defaultApologyStyle).'.' : '').'
';
            $prompt .= 'Do not repeat every negative detail.
';
        }

        $prompt .= 'Do not mention compensation, incentives, discounts, or changing/removing the review.
';
        $prompt .= 'Avoid stock phrases and repetitive openings.
';
        $prompt .= 'Vary your closings naturally. Do not end every reply with "we will share this with the team." For positive reviews, close warmly. Reserve "share with the team" for negative operational feedback. Never use "share with the team" on rating-only reviews. Do not overuse "we hope to welcome you back soon" or "we look forward to welcoming you back" — vary your closings across replies. Alternate naturally with "Thanks again for sharing your experience.", "We are glad you had a great time.", "Looking forward to seeing you again.", "So glad you stopped by.", "Come back anytime.", or end honestly without a generic closer. Do not overuse "we truly appreciate your support" — vary your appreciation phrasing.
';

        $prompt .= 'Use the reviewer name at most once, only if it is real and non-generic.
';
        $prompt .= 'Do not mention internal risk scores, AI, or provider/debug wording.
';
        $prompt .= "IMPORTANT: Third-party reviews. If the reviewer describes someone else's experience, do not use possessive or first-person-experience wording. Do not say 'your wife', 'your anniversary', 'your visit', 'your experience', 'you enjoyed', or 'you had'. Instead use neutral phrasing like 'the concerns raised', 'what was described', 'the situation mentioned', or 'we take feedback about guest treatment seriously'.
";
        $prompt .= 'Return only the reply text.
';

        if (filled($input->brandVoiceTone)) {
            $prompt .= "
Tone guidance: {$input->brandVoiceTone}
";
        }

        return $prompt;
    }

    private function buildUserPrompt(ReviewReplyGenerationInput $input): string
    {
        $reviewText = $input->textUsedForReply ?: ($input->reviewText ?: '');
        $parts = [];

        if (filled($input->rewriteInstruction)) {
            $parts[] = "REWRITE INSTRUCTION:\n{$input->rewriteInstruction}";
        }

        $parts[] = 'Business: '.($input->businessName ?: $input->locationName ?: 'local business');

        if ($input->rating !== null) {
            $parts[] = "Rating: {$input->rating}/5";
        }

        if (filled($input->reviewerName)) {
            $parts[] = "Reviewer name: {$input->reviewerName}";
        }

        if ($reviewText !== '') {
            $parts[] = "Review text:
{$reviewText}";
        }

        if ($input->reviewAspects !== []) {
            $safeAspects = [];
            $weakAspects = [];
            $safeLabels = ['Food', 'Service', 'Atmosphere'];
            foreach ($input->reviewAspects as $aspect) {
                $line = ($aspect['label'] ?? '').': '.($aspect['value'] ?? '');
                if (in_array($aspect['label'] ?? '', $safeLabels, true)) {
                    $safeAspects[] = $line;
                } else {
                    $weakAspects[] = $line;
                }
            }
            if ($safeAspects !== []) {
                $parts[] = 'Safe Google review highlights you may mention when relevant:
'.implode('
', $safeAspects);
            }
            if ($weakAspects !== [] && ! $input->isRatingOnly) {
                $parts[] = 'Provider metadata for context only. Do not mention unless also stated in the review text:
'.implode('
', $weakAspects);
            }
        }

        $notes = [];

        if ($input->isRatingOnly) {
            $notes[] = 'rating-only (no review text)';
        }

        if (filled($input->language)) {
            $notes[] = "reply language: {$input->language}";
        }

        if (filled($input->language)) {
            $hint = $this->languageQualityNote($input->language);

            if ($hint !== null) {
                $notes[] = $hint;
            }
        }

        if (filled($input->publicContactMethod)) {
            $notes[] = "if private follow-up is needed, include: {$input->publicContactMethod}";
        } else {
            if ($input->isRatingOnly && str_starts_with($input->reviewMode, 'rating_only_positive')) {
                $notes[] = 'keep it short, warm and genuine — vary your phrasing, do not say the same thing every time';
            } else {
                $notes[] = 'do not invite the reviewer to contact the business directly. For positive reviews, close warmly without mentioning internal review. For negative/mixed reviews, you may say "we will review this internally," "your feedback helps us improve," "we will look into the concerns raised," or similar varied phrasing';
            }
        }

        if ($notes !== []) {
            $parts[] = 'Notes:
- '.implode('
- ', $notes);
        }

        // Brand Voice guidance — only when fields are filled
        $brandNotes = [];
        if (($input->approvedPhrases ?? []) !== []) {
            $brandNotes[] = 'Approved phrases (optional examples, not required): '.implode('; ', $input->approvedPhrases);
        }
        if (($input->forbiddenPhrases ?? []) !== []) {
            $brandNotes[] = 'Strictly avoid these phrases: '.implode('; ', $input->forbiddenPhrases);
        }
        if (filled($input->complianceNotes)) {
            $brandNotes[] = 'Compliance rules: '.$input->complianceNotes;
        }
        if (filled($input->defaultApologyStyle) && in_array($input->replyStrategy, ['address_complaint', 'deescalate_risk', 'mixed_written'], true)) {
            $brandNotes[] = 'Apology style for negative reviews: '.$input->defaultApologyStyle;
        }
        if ($brandNotes !== []) {
            $parts[] = 'Brand voice guidance:
- '.implode('
- ', $brandNotes);
        }

        return implode('

', $parts);
    }

    private function languageQualityNote(string $language): ?string
    {
        return match (true) {
            $language === 'ro' => 'Use natural Romanian with ă, â, î, ș, ț. Prefer polite forms like vă/dumneavoastră. Vary your closings: do not end every reply with "Vă mai așteptăm cu drag." Alternate naturally with "Vă mulțumim pentru vizită.", "Cu drag,", "Pe curând!", "Vă suntem recunoscători.", or a warm valediction without a formulaic closer.',
            $language === 'es' => 'Use natural Spanish with correct accents and punctuation.',
            $language === 'fr' => 'Use natural French with correct accents and punctuation.',
            $language === 'it' => 'Use natural Italian with correct accents and punctuation.',
            $language === 'pt' => 'Use natural Portuguese with correct accents and punctuation.',
            $language === 'tr' => 'Use natural Turkish with correct characters such as ğ, ü, ş, ı, ö, ç.',
            $language === 'de' => 'Use natural German with correct capitalization and characters such as ä, ö, ü, ß.',
            default => null,
        };
    }

    private function strategyHint(ReviewReplyGenerationInput $input): string
    {
        $rating = (int) ($input->rating ?? 0);
        $sentiment = $input->sentiment ?? '';

        if ($input->requiresHumanEscalation) {
            return 'This is a sensitive concern. Be calm, careful, non-defensive. Use neutral language like "the situation you described." Do not admit facts or repeat specifics.';
        }

        if ($sentiment === 'negative' || $rating <= 2) {
            return 'The reviewer had a negative experience. Thank them sincerely, apologize, and acknowledge the concern broadly. Do not list every complaint. Offer a path to follow up privately.';
        }

        if ($rating === 3 || $sentiment === 'mixed') {
            return 'The reviewer had mixed feedback. Thank them, mention a positive if there is one, apologize broadly for what fell short. Keep it balanced.';
        }

        return 'The reviewer had a positive experience. Thank them warmly. Mention 1-2 highlights if naturally present. Keep it concise and human.';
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
}
