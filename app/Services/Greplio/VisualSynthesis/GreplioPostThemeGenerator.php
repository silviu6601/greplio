<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 20M — central POST_THEME extractor.
 *
 * Reads the FULL exact Google Post and returns ONE concise communication
 * theme (approximately 3-10 words). The theme is MESSAGE, never SCENE: no
 * business name, city, staff/customer/patient identities, premises,
 * category-scene instructions or isolated visual objects. The theme is
 * extracted through GreplioAiRouter; at most ONE deterministic correction
 * call is allowed when a generated theme fails validation.
 */
final class GreplioPostThemeGenerator
{
    public const PROMPT_VERSION = 'STEP20M_POST_THEME_V1';

    private const MAX_CORRECTION_CALLS = 1;

    private const MIN_WORDS = 3;

    private const MAX_WORDS = 10;

    /**
     * Message-level cues proving the theme communicates the post instead of
     * collapsing into an object or scene.
     *
     * @var array<int, string>
     */
    private const MESSAGE_CUES = [
        'feedback', 'patience', 'wait', 'busy', 'visit', 'booking', 'book',
        'plan', 'celebration', 'party', 'event', 'experience', 'care',
        'information', 'dental', 'oral', 'service', 'thank', 'appreciat',
        'welcome', 'pleasant', 'enjoy', 'schedule', 'availability', 'contact',
        'timing', 'communication', 'smile', 'răbdare', 'aștept', 'planific',
        'vizit', 'mulțum', 'plăcut', 'servici', 'îngrijire', 'dentar',
        'informații', 'program', 'disponibil',
    ];

    /**
     * Isolated object words that are possible visual representations but are
     * never themselves a POST THEME.
     *
     * @var array<int, string>
     */
    private const OBJECT_NOUNS = [
        'hourglass', 'calendar', 'clock', 'phone', 'paper', 'paperwork',
        'pencil', 'glass', 'table', 'toothbrush', 'notebook', 'pen', 'watch',
    ];

    /**
     * Role words that recreate business staff/customers/patients.
     *
     * @var array<int, string>
     */
    private const SCENE_ROLE_WORDS = [
        'diners', 'patients', 'waiter', 'waiters', 'waitress', 'waitresses',
        'bartender', 'bartenders', 'server', 'servers', 'staff', 'dentist',
        'dentists', 'hygienist', 'hygienists',
    ];

    /**
     * Ownership/premises wording that turns a theme into a business scene.
     *
     * @var array<int, string>
     */
    private const SCENE_PLACE_PHRASES = [
        'our restaurant', 'our bar', 'our clinic', 'our venue', 'our team',
        'our staff', 'our customers', 'our guests', 'our patients',
        'guests at', 'customers at', 'diners at', 'patients at',
        'inside the restaurant', 'inside the bar', 'inside the clinic',
        'inside the venue', 'at the restaurant', 'at the bar', 'at the clinic',
        'at the venue', 'at the rooftop',
    ];

    public function __construct(
        private readonly GreplioAiRouter $router,
    ) {}

    /**
     * Extract the central communication theme of the exact Google Post.
     *
     * @param  array<int, string>  $protectedTokens
     * @return array<string, mixed>
     */
    public function generate(string $postText, array $protectedTokens = []): array
    {
        $postText = trim($postText);
        $calls = 0;
        $correctionUsed = false;
        $raw = null;

        for ($attempt = 1; $attempt <= 1 + self::MAX_CORRECTION_CALLS; $attempt++) {
            $calls++;
            try {
                $result = $this->router->run(
                    GreplioAiTask::POST_THEME,
                    [
                        'system' => $this->systemPrompt($attempt > 1),
                        'prompt' => $this->userPrompt($postText, $protectedTokens, $attempt > 1),
                    ],
                    [
                        'max_output_tokens' => 8000,
                        'reasoning_effort' => 'low',
                    ],
                );
            } catch (Throwable $exception) {
                return $this->failure($this->exceptionReason($exception), $calls);
            }

            $raw = trim((string) $result->content);
            $theme = $this->normalize($raw);
            $validation = $this->validate($theme, $protectedTokens);
            if ($validation['valid']) {
                return [
                    'ok' => true,
                    'task' => GreplioAiTask::POST_THEME,
                    'provider' => $result->provider,
                    'model' => $result->model,
                    'theme' => $theme,
                    'word_count' => GreplioSimpleGooglePostImagePromptCompiler::wordCount($theme),
                    'business_name_present' => $validation['business_name_present'],
                    'city_present' => $validation['city_present'],
                    'object_or_scene_present' => false,
                    'calls' => $calls,
                    'correction_used' => $correctionUsed,
                    'raw' => $raw,
                ];
            }

            $correctionUsed = true;
            if ($attempt === 1 + self::MAX_CORRECTION_CALLS) {
                return $this->failure(
                    'theme_validation:'.implode(',', $validation['errors']),
                    $calls,
                    $this->resultMeta($result),
                    $raw,
                    $validation['errors'],
                );
            }
        }

        return $this->failure('theme_internal', $calls, null, $raw);
    }

    private function systemPrompt(bool $correction): string
    {
        $system = 'You identify the central communication theme of a Google Business Profile post for a separate image generator. '
            .'The theme is the MESSAGE of the post, never a SCENE and never an object. '
            .'Return only a short phrase of approximately 3-10 words in English, with no explanation. '
            .'Do not include the business name, city, address, staff/customer identities, patients, diners, specific premises, category names unless necessary, or visual scene instructions. '
            .'Do not output visual objects such as hourglass, calendar, clock, phone, paper, paperwork, pencil, glass, table or toothbrush — those are possible visual representations, not the theme.';
        if ($correction) {
            $system .= ' Your previous attempt failed deterministic validation. Fix exactly the reported problem: keep only the central message in 3-10 English words, with no business identity, no scene/roles and no isolated object.';
        }

        return $system;
    }

    /**
     * @param  array<int, string>  $protectedTokens
     */
    private function userPrompt(string $postText, array $protectedTokens, bool $correction): string
    {
        $prompt = 'Identify the central communication theme of this Google Business Profile post.'
            ."\n\nReturn a short phrase of approximately 3-10 words."
            ."\n\nDo not include:\n- business name\n- city\n- address\n- staff/customer identities\n- patients or diners\n- specific premises\n- category name unless necessary\n- visual scene instructions."
            ."\n\nFocus on what the post is communicating (MESSAGE, not SCENE)."
            ."\n\nWrite the phrase in English."
            ."\n\nExamples:\n\"customer feedback and a pleasant experience\"\n\"patience during busy periods\"\n\"planning a visit\"\n\"planning a celebration\"\n\"dental care information before scheduling\""
            ."\n\nGoogle Post:\n".$postText;
        $forbidden = array_values(array_filter(array_map(
            fn (string $token): string => trim($token),
            $protectedTokens,
        )));
        if ($forbidden !== []) {
            $prompt .= "\n\nForbidden words that MUST NOT appear in your output: ".implode(', ', $forbidden).'.';
        }
        if ($correction) {
            $prompt .= "\n\nFix your previous output: return only the central communication message, no business identity, no scene/roles and no isolated object.";
        }

        return $prompt;
    }

    /**
     * @param  array<int, string>  $protectedTokens
     * @return array<string, mixed>
     */
    private function validate(string $theme, array $protectedTokens): array
    {
        $errors = [];
        $lower = mb_strtolower($theme);
        $words = GreplioSimpleGooglePostImagePromptCompiler::wordCount($theme);
        if ($words < self::MIN_WORDS || $words > self::MAX_WORDS) {
            $errors[] = 'word_count_'.$words;
        }
        if ($this->containsProtectedToken($lower, $protectedTokens)) {
            $errors[] = 'business_or_city_present';
        }
        foreach (self::SCENE_ROLE_WORDS as $word) {
            if ($this->containsWord($lower, $word)) {
                $errors[] = 'scene_role_'.$word;
                break;
            }
        }
        foreach (self::SCENE_PLACE_PHRASES as $phrase) {
            if (str_contains($lower, $phrase)) {
                $errors[] = 'scene_place_phrase';
                break;
            }
        }
        $hasMessageCue = false;
        foreach (self::MESSAGE_CUES as $cue) {
            if (str_contains($lower, $cue)) {
                $hasMessageCue = true;
                break;
            }
        }
        $hasObject = false;
        foreach (self::OBJECT_NOUNS as $object) {
            if ($this->containsWord($lower, $object)) {
                $hasObject = true;
                break;
            }
        }
        if (! $hasMessageCue || $hasObject) {
            $errors[] = $hasObject ? 'isolated_object_collapse' : 'message_theme_missing';
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'word_count' => $words,
            'business_name_present' => $this->containsProtectedToken($lower, $protectedTokens),
            'city_present' => $this->containsProtectedToken($lower, $protectedTokens),
            'object_or_scene_present' => $hasObject || $errors !== [],
        ];
    }

    /**
     * @param  array<int, string>  $protectedTokens
     */
    private function containsProtectedToken(string $lower, array $protectedTokens): bool
    {
        foreach (array_filter($protectedTokens) as $token) {
            $normalized = mb_strtolower(trim((string) $token));
            // Two-letter values (e.g. the state code "IS") must never be
            // substring-matched inside ordinary English words ("is").
            if ($normalized !== '' && mb_strlen($normalized) >= 3 && $this->containsWord($lower, $normalized)) {
                return true;
            }
        }

        return false;
    }

    private function containsWord(string $lower, string $word): bool
    {
        return preg_match('/\b'.preg_quote($word, '/').'\b/u', $lower) === 1;
    }

    private function normalize(string $raw): string
    {
        $text = trim($raw);
        $text = preg_replace('/^(post theme|theme|central theme|communication theme)\s*[:—-]\s*/i', '', $text);
        $text = trim($text, " \t\n\r\0\x0B\"'“”‘’.,;:—-");

        return preg_replace('/\s+/', ' ', $text) ?? $text;
    }

    /**
     * @param  array<string, mixed>|null  $meta
     * @param  array<int, string>|null  $validationErrors
     * @return array<string, mixed>
     */
    private function failure(
        string $reason,
        int $calls,
        ?array $meta = null,
        ?string $raw = null,
        ?array $validationErrors = null,
    ): array {
        return array_merge([
            'ok' => false,
            'reason' => $reason,
            'theme' => null,
            'calls' => $calls,
            'raw' => $raw,
            'validation_errors' => $validationErrors,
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
            return 'theme_provider_'.$exception->errorCategory;
        }

        return 'theme_unknown';
    }
}
