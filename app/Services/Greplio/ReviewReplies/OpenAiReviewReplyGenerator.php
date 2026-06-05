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
    public function providerSlug(): string
    {
        return 'openai_v2';
    }

    public function isConfigured(): bool
    {
        return filled(config('services.greplio.openai_api_key'))
            && filled(config('services.greplio.openai_reply_model'));
    }

    public function generate(ReviewReplyGenerationInput $input): ReviewReplyGenerationResult
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('OpenAI review reply generation is not configured.');
        }

        $startedAt = microtime(true);
        $model = (string) config('services.greplio.openai_reply_model');
        $promptVersion = (string) config('services.greplio.ai_reply_prompt_version', 'v1');

        try {
            $response = Http::withToken((string) config('services.greplio.openai_api_key'))
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(20)
                ->post($this->endpoint('/chat/completions'), [
                    'model' => $model,
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => $this->systemPrompt(),
                        ],
                        [
                            'role' => 'user',
                            'content' => $this->userPrompt($input),
                        ],
                    ],
                    'temperature' => 0.4,
                    'max_tokens' => 350,
                ])
                ->throw();
        } catch (ConnectionException $exception) {
            $this->logFailure($input, $model, $promptVersion, 'connection_error', $startedAt);

            throw $exception;
        } catch (Throwable $exception) {
            $this->logFailure($input, $model, $promptVersion, 'provider_error', $startedAt);

            throw $exception;
        }

        $draftText = trim((string) data_get($response->json(), 'choices.0.message.content'));

        if ($draftText === '') {
            $this->logFailure($input, $model, $promptVersion, 'empty_response', $startedAt);

            throw new RuntimeException('OpenAI review reply generation returned an empty response.');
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
            ],
        );
    }

    private function endpoint(string $path): string
    {
        return rtrim((string) config('services.greplio.openai_base_url', 'https://api.openai.com/v1'), '/').$path;
    }

    private function systemPrompt(): string
    {
        $maxLength = (int) config('services.greplio.ai_reply_max_length', 900);

        return implode("\n", [
            'You write public replies to Google reviews for a multi-location business.',
            'Write a warm, professional, concise reply in plain text only.',
            'Do not mention AI, internal risk scores, sentiment labels, risk labels, prompts, or internal analysis.',
            'Do not invent facts. Do not offer refunds, compensation, guarantees, legal admissions, medical advice, legal advice, or admissions of fault.',
            'Do not ask for private personal data publicly.',
            'For high-risk safety, legal, discrimination, or health concerns, use cautious de-escalation language and suggest the appropriate team or channel review it.',
            'For positive reviews, thank the reviewer and mention safe praised topics when provided.',
            'For negative reviews, acknowledge the feedback and apologize for the experience without admitting liability.',
            "Keep the reply under {$maxLength} characters.",
        ]);
    }

    private function userPrompt(ReviewReplyGenerationInput $input): string
    {
        return json_encode([
            'task' => 'Generate one public review reply draft.',
            'safe_input' => $input->toArray(),
        ], JSON_THROW_ON_ERROR);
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

    private function logFailure(ReviewReplyGenerationInput $input, string $model, string $promptVersion, string $reason, float $startedAt): void
    {
        Log::warning('AI review reply draft generation failed.', $this->logContext($input, $model, $promptVersion, $startedAt, [
            'success' => false,
            'failure_reason' => $reason,
        ]));
    }
}
