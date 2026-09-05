<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 20L — sanitized visual meaning generator.
 *
 * Converts the FULL Google Post (plus canonical business category and post
 * language) into ONE concise sanitized meaning sentence. The meaning is NOT
 * an image scene, focus, prompt, motif or composition: it is the post's
 * whole useful semantic meaning after business/location identity has been
 * removed. Business category and the primary (plus important secondary)
 * message must survive; isolated generic objects/metaphors are rejected.
 *
 * The bounded experiment prefers the strongest configured DeepSeek model for
 * the task (deepseek-v4-pro when configured); otherwise the canonical
 * configured model is used and reported by the caller.
 */
final class GreplioSanitizedVisualMeaningGenerator
{
    public const PROMPT_VERSION = 'STEP20L_SANITIZED_VISUAL_MEANING_V1';

    private const MAX_CORRECTION_CALLS = 1;

    private const MIN_WORDS = 12;

    private const MAX_WORDS = 45;

    /**
     * Message-level meaning cues used to prove the primary/secondary message
     * survived sanitization (deterministic best-effort backstop).
     *
     * @var array<int, string>
     */
    private const MESSAGE_CUES = [
        'feedback', 'service', 'timing', 'wait', 'patience', 'visit', 'booking',
        'planning', 'plan', 'information', 'atmosphere', 'experience',
        'appreciation', 'pleasant', 'party', 'event', 'schedule', 'contact',
        'oral', 'care', 'guest', 'preparing', 'vizit', 'aștept', 'răbdare',
        'mulțumim', 'plăcut', 'servici', 'informații', 'program', 'îngrijire',
        'dentar', 'disponibilitate',
    ];

    /**
     * Category cue synonyms per canonical category value.
     *
     * @var array<string, array<int, string>>
     */
    private const CATEGORY_CUE_SYNONYMS = [
        'bar' => ['bar', 'rooftop', 'lounge', 'hospitality', 'drinks', 'venue'],
        'restaurant' => ['restaurant', 'hospitality', 'dining'],
        'lounge bar' => ['lounge', 'bar', 'rooftop', 'hospitality'],
        'dental_clinic' => ['dental', 'oral', 'clinic', 'teeth', 'smile', 'care'],
        'dental clinic' => ['dental', 'oral', 'clinic', 'teeth', 'smile', 'care', 'dentar', 'îngrijire'],
    ];

    /**
     * Ownership/premises wording that encourages documentary depiction.
     *
     * @var array<int, string>
     */
    private const OWNERSHIP_PHRASES = [
        'our restaurant', 'our clinic', 'our venue', 'our bar', 'our team',
        'our staff', 'our customers', 'our patients', 'our location', 'our premises',
    ];

    public function __construct(
        private readonly GreplioAiRouter $router,
    ) {}

    /**
     * Sanitize the full post into one category-preserving meaning sentence.
     *
     * @param  array<int, string>  $protectedTokens
     * @return array<string, mixed>
     */
    public function generate(string $postText, string $category, string $language, array $protectedTokens = []): array
    {
        $postText = trim($postText);
        $category = trim($category);
        $calls = 0;
        $correctionUsed = false;
        $raw = null;

        for ($attempt = 1; $attempt <= 1 + self::MAX_CORRECTION_CALLS; $attempt++) {
            $calls++;
            try {
                $result = $this->router->run(
                    GreplioAiTask::SANITIZED_VISUAL_MEANING,
                    [
                        'system' => $this->systemPrompt($language, $attempt > 1),
                        'prompt' => $this->userPrompt($postText, $category, $protectedTokens, $attempt > 1),
                    ],
                    [
                        'model' => $this->meaningModel(),
                        'max_output_tokens' => 8000,
                        'reasoning_effort' => 'low',
                    ],
                );
            } catch (Throwable $exception) {
                return $this->failure('meaning_provider_'.$this->exceptionReason($exception), $calls);
            }

            $raw = trim((string) $result->content);
            $meaning = $this->normalize($raw);
            $validation = $this->validate($meaning, $category, $protectedTokens);
            if ($validation['valid']) {
                return [
                    'ok' => true,
                    'task' => GreplioAiTask::SANITIZED_VISUAL_MEANING,
                    'provider' => $result->provider,
                    'model' => $result->model,
                    'meaning' => $meaning,
                    'word_count' => GreplioSimpleGooglePostImagePromptCompiler::wordCount($meaning),
                    'category_context_present' => $validation['category_context_present'],
                    'primary_message_present' => $validation['primary_message_present'],
                    'business_name_present' => $validation['business_name_present'],
                    'city_present' => $validation['city_present'],
                    'calls' => $calls,
                    'correction_used' => $correctionUsed,
                    'raw' => $raw,
                ];
            }

            $correctionUsed = true;
            if ($attempt === 1 + self::MAX_CORRECTION_CALLS) {
                return $this->failure('meaning_validation:'.implode(',', $validation['errors']), $calls, $this->resultMeta($result), $raw);
            }
        }

        return $this->failure('meaning_internal', $calls, null, $raw);
    }

    private function meaningModel(): string
    {
        // deepseek-v4-pro is used only when it is the configured DeepSeek
        // model; otherwise the canonical configured model is used.
        return (string) config('services.greplio.ai_manager.providers.deepseek.model', 'deepseek-v4-flash');
    }

    private function systemPrompt(string $language, bool $correction): string
    {
        $system = 'You rewrite the meaning of a Google Business Profile post for an image generator. '
            .'Preserve the business category or service context, the main message, and any important secondary meaning. '
            .'Remove the business name, city/address/location identity, claims about actual premises, identities of actual staff/customers/patients, exact products/dishes/menu items (unless explicitly grounded in the post), and anything that would encourage recreating the specific business. '
            .'The output MUST NOT contain the business name or any city or place name; write purely generically (for example "the restaurant", "the clinic", "the bar"). Write the meaning in English. '
            .'Never add new services, products, offers or facilities. '
            .'Do NOT reduce the post to a single metaphor or generic object, and do not use ownership wording such as "our restaurant", "our clinic" or "our venue". '
            .'The result is meaning only, not an image scene or prompt.';
        if ($correction) {
            $system .= ' Your previous attempt failed deterministic validation. Fix exactly the reported problems and return one natural sentence of approximately 15-35 words.';
        }

        return $system.' Post language: '.$language.'.';
    }

    /**
     * @param  array<int, string>  $protectedTokens
     */
    private function userPrompt(string $postText, string $category, array $protectedTokens, bool $correction): string
    {
        $prompt = 'Rewrite the meaning of this Google Business Profile post for an image generator.'
            ."\n\nPreserve:\n- the business category or service context\n- the main message\n- important secondary meaning needed to understand the post."
            ."\n\nRemove:\n- the business name\n- city/address/location identity\n- claims about what the actual premises look like\n- identities of actual staff/customers/patients\n- exact products, dishes or menu items unless the post genuinely depends on them and they are explicitly grounded\n- anything that would encourage an image generator to recreate the specific business."
            ."\nThe output MUST NOT contain the business name or any city or place name. Write the meaning in English, purely generically."
            ."\n\nDo NOT reduce the post to a single metaphor or generic object."
            ."\nThe result should still make the business category and the post's main idea obvious."
            ."\n\nReturn one natural sentence of approximately 15-35 words."
            ."\n\nBusiness category:\n".$category
            ."\n\nGoogle Post:\n".$postText;
        $forbidden = array_values(array_filter(array_map(
            fn (string $token): string => trim($token),
            $protectedTokens,
        )));
        if ($forbidden !== []) {
            $prompt .= "\n\nForbidden words that MUST NOT appear in your output: ".implode(', ', $forbidden).'.';
        }
        if ($correction) {
            $prompt .= "\n\nFix your previous output: preserve category + message, remove identity, and do not collapse to an object.";
        }

        return $prompt;
    }

    /**
     * @param  array<int, string>  $protectedTokens
     * @return array<string, mixed>
     */
    private function validate(string $meaning, string $category, array $protectedTokens): array
    {
        $errors = [];
        $words = GreplioSimpleGooglePostImagePromptCompiler::wordCount($meaning);
        if ($words < self::MIN_WORDS || $words > self::MAX_WORDS) {
            $errors[] = 'word_count_'.$words;
        }
        if ($this->containsProtectedToken($meaning, $protectedTokens)) {
            $errors[] = 'protected_token_present';
        }
        $lower = mb_strtolower($meaning);
        foreach (self::OWNERSHIP_PHRASES as $phrase) {
            if (str_contains($lower, $phrase)) {
                $errors[] = 'ownership_wording';
                break;
            }
        }
        $categoryContextPresent = false;
        foreach ($this->categoryCues($category) as $cue) {
            if (str_contains($lower, $cue)) {
                $categoryContextPresent = true;
                break;
            }
        }
        $primaryMessagePresent = false;
        foreach (self::MESSAGE_CUES as $cue) {
            if (str_contains($lower, $cue)) {
                $primaryMessagePresent = true;
                break;
            }
        }
        if (! $categoryContextPresent) {
            $errors[] = 'category_context_missing';
        }
        if (! $primaryMessagePresent) {
            $errors[] = 'primary_message_missing';
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'word_count' => $words,
            'business_name_present' => $this->containsProtectedToken($meaning, $protectedTokens),
            'city_present' => $this->containsProtectedToken($meaning, $protectedTokens),
            'category_context_present' => $categoryContextPresent,
            'primary_message_present' => $primaryMessagePresent,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function categoryCues(string $category): array
    {
        $normalized = mb_strtolower(trim($category));
        $spaced = str_replace('_', ' ', $normalized);
        $cues = array_values(array_filter([$normalized, $spaced]));
        foreach (self::CATEGORY_CUE_SYNONYMS as $key => $synonyms) {
            if (str_contains($spaced, $key)) {
                $cues = array_merge($cues, $synonyms);
            }
        }

        return array_values(array_unique(array_filter($cues)));
    }

    /**
     * @param  array<int, string>  $protectedTokens
     */
    private function containsProtectedToken(string $meaning, array $protectedTokens): bool
    {
        $lower = mb_strtolower($meaning);
        foreach (array_filter($protectedTokens) as $token) {
            $normalized = mb_strtolower(trim((string) $token));
            // Two-letter values (e.g. the state code "IS") must never be
            // substring-matched inside ordinary English words ("is").
            if ($normalized !== '' && mb_strlen($normalized) >= 3 && preg_match('/\b'.preg_quote($normalized, '/').'\b/u', $lower) === 1) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $raw): string
    {
        $text = trim($raw);
        $text = preg_replace('/^(sanitized visual meaning|sanitized meaning|meaning|rewrite)\s*[:—-]\s*/i', '', $text);
        $text = trim($text, " \t\n\r\0\x0B\"'“”‘’");

        return preg_replace('/\s+/', ' ', $text) ?? $text;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @return array<string, mixed>
     */
    private function failure(string $reason, int $calls, ?array $meta = null, ?string $raw = null): array
    {
        return array_merge([
            'ok' => false,
            'reason' => $reason,
            'meaning' => null,
            'calls' => $calls,
            'raw' => $raw,
        ], $meta ?? []);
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

    private function exceptionReason(Throwable $exception): string
    {
        if ($exception instanceof GreplioAiException) {
            return $exception->errorCategory;
        }

        return 'unknown';
    }
}
