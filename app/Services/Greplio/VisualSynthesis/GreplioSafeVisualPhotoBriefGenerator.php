<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 20K — safe visual photo brief generator.
 *
 * Receives ONLY the safe visual focus (never the post, business name, city
 * or address) and returns ONE generic photographic scene sentence.
 */
final class GreplioSafeVisualPhotoBriefGenerator
{
    public const PROMPT_VERSION = 'STEP20K_SAFE_PHOTO_BRIEF_V1';

    private const MAX_WORDS = 55;

    /**
     * Business-role / business-premise literals that would make the scene
     * look like the actual business (deterministic backstop only).
     *
     * @var array<int, string>
     */
    private const BUSINESS_SCENE_TERMS = [
        'waiter',
        'waitress',
        'bartender',
        'server',
        'chef',
        'hostess',
        'receptionist',
        'cashier',
        'restaurant staff',
        'dental clinic',
        'dental chair',
        'dentist',
        'patient',
        'treatment room',
        'operating room',
        'signage',
        'logo',
    ];

    public function __construct(
        private readonly GreplioAiRouter $router,
    ) {}

    /**
     * Build one neutral photo brief from the focus phrase only.
     *
     * @return array<string, mixed>
     */
    public function generate(string $focus, ?string $businessName = null, ?string $city = null): array
    {
        $focus = trim($focus);

        try {
            $result = $this->router->run(
                GreplioAiTask::SAFE_PHOTO_BRIEF,
                [
                    'system' => $this->systemPrompt(),
                    'prompt' => $this->userPrompt($focus),
                ],
                [
                    'max_output_tokens' => 4000,
                    'reasoning_effort' => 'low',
                ],
            );
        } catch (Throwable $exception) {
            return $this->failure($this->exceptionReason($exception));
        }

        $raw = trim((string) $result->content);
        $brief = $this->normalize($raw);
        $validation = $this->validate($brief, $businessName, $city);
        if ($validation !== null) {
            return $this->failure((string) $validation['reason'], $this->resultMeta($result), $raw, (string) $validation['message']);
        }

        return [
            'ok' => true,
            'task' => GreplioAiTask::SAFE_PHOTO_BRIEF,
            'provider' => $result->provider,
            'model' => $result->model,
            'brief' => $brief,
            'word_count' => GreplioSimpleGooglePostImagePromptCompiler::wordCount($brief),
            'raw' => $raw,
        ];
    }

    private function systemPrompt(): string
    {
        return 'You describe ONE professional, high-quality realistic photographic scene that communicates a given visual focus. '
            .'The scene must be generic and must not look like a photograph of a specific business. '
            .'Avoid actual staff, customers in business roles, identifiable premises, logos, signage, exact products, menu items, unique interiors or exteriors, and recognizable locations. '
            .'Prefer an ordinary real-world action, object, or moment. Return one sentence only, with no labels and no explanation.';
    }

    private function userPrompt(string $focus): string
    {
        return 'Describe one professional, high-quality realistic photographic scene that communicates this visual focus:'
            ."\n\n".$focus
            ."\n\nThe scene must be generic and must not look like a photograph of a specific business. "
            .'Avoid actual staff, customers in business roles, identifiable premises, logos, signage, exact products, menu items, unique interiors or exteriors, or recognizable locations. '
            ."Prefer an ordinary real-world action, object, or moment.\n\nReturn one sentence only.";
    }

    /**
     * @return array<string, mixed>|null
     */
    private function validate(string $brief, ?string $businessName, ?string $city): ?array
    {
        if ($brief === '') {
            return ['reason' => 'brief_empty', 'message' => 'photo brief is empty'];
        }
        $words = GreplioSimpleGooglePostImagePromptCompiler::wordCount($brief);
        if ($words < 4 || $words > self::MAX_WORDS) {
            return ['reason' => 'brief_word_count', 'message' => 'photo brief must be one sentence (4-'.self::MAX_WORDS.' words)'];
        }
        $lower = mb_strtolower($brief);
        foreach (self::BUSINESS_SCENE_TERMS as $term) {
            if (str_contains($lower, $term)) {
                return ['reason' => 'brief_business_scene', 'message' => 'photo brief must stay generic (rejected term: '.$term.')'];
            }
        }
        foreach (array_filter([$businessName, $city]) as $token) {
            $normalized = mb_strtolower(trim((string) $token));
            if ($normalized !== '' && str_contains($lower, $normalized)) {
                return ['reason' => 'brief_business_metadata', 'message' => 'photo brief contains business/location name'];
            }
        }

        return null;
    }

    private function normalize(string $raw): string
    {
        $text = trim($raw);
        $text = preg_replace('/^(photo brief|scene|brief)\s*[:—-]\s*/i', '', $text);
        $text = trim($text, " \t\n\r\0\x0B\"'“”‘’");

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
            'brief' => null,
            'raw' => $raw,
        ], $meta ?? []);
    }

    private function exceptionReason(Throwable $exception): string
    {
        if ($exception instanceof GreplioAiException) {
            return 'brief_provider_'.$exception->errorCategory;
        }

        return 'brief_unknown';
    }
}
