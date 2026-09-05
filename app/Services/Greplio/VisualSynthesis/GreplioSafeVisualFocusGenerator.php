<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 20K — safe visual focus generator.
 *
 * The only job of this service is to choose WHICH part of the post should
 * be visualized. It never designs the image, never adds business metadata,
 * and rejects vague concepts that push image models toward fake business
 * scenes (e.g. "great service", "friendly staff").
 */
final class GreplioSafeVisualFocusGenerator
{
    public const PROMPT_VERSION = 'STEP20K_SAFE_VISUAL_FOCUS_V1';

    public const MIN_WORDS = 2;

    public const MAX_WORDS = 6;

    /**
     * Vague ideas are never acceptable as a visual focus.
     *
     * @var array<int, string>
     */
    private const VAGUE_FOCUS_PHRASES = [
        'great service',
        'friendly service',
        'excellent service',
        'amazing service',
        'quality service',
        'exceptional service',
        'great atmosphere',
        'warm atmosphere',
        'beautiful atmosphere',
        'friendly staff',
        'excellent team',
        'great team',
        'professional team',
        'premium experience',
        'welcoming hospitality',
        'perfect hospitality',
    ];

    public function __construct(
        private readonly GreplioAiRouter $router,
    ) {}

    /**
     * Select one safe visual focus from the exact Google Post text.
     *
     * @return array<string, mixed>
     */
    public function generate(string $postText, ?string $businessName = null, ?string $city = null): array
    {
        $postText = trim($postText);

        try {
            $result = $this->router->run(
                GreplioAiTask::SAFE_VISUAL_FOCUS,
                [
                    'system' => $this->systemPrompt(),
                    'prompt' => $this->userPrompt($postText),
                ],
                [
                    'max_output_tokens' => 8000,
                    'reasoning_effort' => 'low',
                ],
            );
        } catch (Throwable $exception) {
            return $this->failure($this->exceptionReason($exception));
        }

        $raw = trim((string) $result->content);
        $focus = $this->normalize($raw);
        $validation = $this->validate($focus, $businessName, $city);
        if ($validation !== null) {
            return $this->failure((string) $validation['reason'], $this->resultMeta($result), $raw, (string) $validation['message']);
        }

        return [
            'ok' => true,
            'task' => GreplioAiTask::SAFE_VISUAL_FOCUS,
            'provider' => $result->provider,
            'model' => $result->model,
            'focus' => $focus,
            'word_count' => GreplioSimpleGooglePostImagePromptCompiler::wordCount($focus),
            'raw' => $raw,
        ];
    }

    private function systemPrompt(): string
    {
        return 'You select the single safest part of a Google Business Profile post to visualize in a professional photograph. '
            .'You never design the image itself and you never invent marketing messages: the chosen part must be clearly present in the post text. '
            .'Vague ideas such as "great service", "atmosphere", "quality", "premium experience" or "friendly staff" are never acceptable because they push image models toward fake business scenes.';
    }

    private function userPrompt(string $postText): string
    {
        return 'Read this Google Business Profile post.'
            ."\n\nChoose ONE part of the message that can be represented clearly in a professional photograph without depicting the actual business, its premises, staff, customers, products, menu items, signage, or unique location."
            ."\n\nPrefer a concrete action, object, or everyday moment over vague ideas like \"great service\", \"atmosphere\", \"quality\", or \"friendly staff\"."
            ."\n\nReturn only a short visual focus of 2-6 words, with no explanation, no quotes and no labels."
            ."\n\nGoogle Post:\n".$postText;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validate(string $focus, ?string $businessName, ?string $city): ?array
    {
        if ($focus === '') {
            return ['reason' => 'focus_empty', 'message' => 'focus is empty'];
        }
        $words = GreplioSimpleGooglePostImagePromptCompiler::wordCount($focus);
        if ($words < self::MIN_WORDS || $words > self::MAX_WORDS) {
            return ['reason' => 'focus_word_count', 'message' => 'focus must be 2-6 words'];
        }
        $lower = mb_strtolower($focus);
        foreach (self::VAGUE_FOCUS_PHRASES as $phrase) {
            if (str_contains($lower, $phrase)) {
                return ['reason' => 'vague_focus', 'message' => 'vague focus rejected: '.$phrase];
            }
        }
        foreach (array_filter([$businessName, $city]) as $token) {
            $normalized = mb_strtolower(trim((string) $token));
            if ($normalized !== '' && str_contains($lower, $normalized)) {
                return ['reason' => 'focus_business_metadata', 'message' => 'focus contains business/location name'];
            }
        }

        return null;
    }

    private function normalize(string $raw): string
    {
        $text = trim($raw);
        $text = preg_replace('/^(visual focus|focus|safe visual focus|safe focus)\s*[:—-]\s*/i', '', $text);
        $text = trim($text, " \t\n\r\0\x0B\"'“”‘’.,;:—-");

        return preg_replace('/\s+/', ' ', $text) ?? $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function resultMeta(GreplioAiResult $result): array
    {
        return [
            'task' => $result->task,
            'provider' => $result->provider,
            'model' => $result->model,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @return array<string, mixed>
     */
    private function failure(string $reason, ?array $meta = null, ?string $raw = null, ?string $message = null): array
    {
        return array_merge([
            'ok' => false,
            'reason' => $reason,
            'message' => $message,
            'focus' => null,
            'raw' => $raw,
        ], $meta ?? []);
    }

    private function exceptionReason(Throwable $exception): string
    {
        if ($exception instanceof GreplioAiException) {
            return 'focus_provider_'.$exception->errorCategory;
        }

        return 'focus_unknown';
    }
}
