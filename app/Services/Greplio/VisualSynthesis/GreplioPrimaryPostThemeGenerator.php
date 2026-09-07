<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Constants\GreplioAiTask;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use Throwable;

/**
 * Step 20M.2 — PRIMARY_POST_THEME extractor.
 *
 * Reads the FULL exact Google Post and returns ONE primary message that an
 * accompanying image should visually support. The category is provided
 * separately, so the theme never duplicates the category world. The theme
 * is a single dominant visual message, never a summary of every idea in the
 * post, never an object and never a scene. At most ONE deterministic
 * correction call is allowed when a generated theme fails validation.
 */
final class GreplioPrimaryPostThemeGenerator
{
    public const PROMPT_VERSION = 'STEP20M2_PRIMARY_POST_THEME_V1';

    private const MAX_CORRECTION_CALLS = 1;

    private const MIN_WORDS = 2;

    private const MAX_WORDS = 9;

    /**
     * Idea-domain cues used by the multiple-independent-ideas backstop.
     *
     * @var array<int, string>
     */
    private const PLANNING_CUES = [
        'plan', 'planning', 'celebration', 'celebrat', 'book', 'booking',
        'visit', 'schedule', 'schedul', 'availability', 'prepar', 'attend',
    ];

    /**
     * @var array<int, string>
     */
    private const EXPERIENCE_CUES = [
        'feedback', 'service', 'experience', 'atmosphere', 'thank',
        'appreciat', 'patience', 'wait',
    ];

    /**
     * Scene/role wording that turns a theme into a business scene.
     *
     * @var array<int, string>
     */
    private const SCENE_ROLE_WORDS = [
        'diners', 'patients', 'waiter', 'waiters', 'waitress', 'waitresses',
        'bartender', 'bartenders', 'server', 'servers', 'staff', 'dentist',
        'dentists', 'hygienist', 'hygienists',
    ];

    /**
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

    /**
     * Isolated objects are never themselves a PRIMARY_POST_THEME.
     *
     * @var array<int, string>
     */
    private const OBJECT_NOUNS = [
        'hourglass', 'calendar', 'clock', 'phone', 'paper', 'paperwork',
        'pencil', 'glass', 'table', 'toothbrush', 'notebook', 'pen', 'watch',
        'clipboard',
    ];

    /**
     * Message-level cues proving the phrase communicates a message.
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

    public function __construct(
        private readonly GreplioAiRouter $router,
    ) {}

    /**
     * Extract the ONE primary visual message of the exact Google Post.
     *
     * @param  array<int, string>  $protectedTokens
     * @param  array<int, string>  $categoryTokens
     * @return array<string, mixed>
     */
    public function generate(string $postText, array $protectedTokens = [], array $categoryTokens = []): array
    {
        $postText = trim($postText);
        $calls = 0;
        $correctionUsed = false;
        $raw = null;

        for ($attempt = 1; $attempt <= 1 + self::MAX_CORRECTION_CALLS; $attempt++) {
            $calls++;
            try {
                $result = $this->router->run(
                    GreplioAiTask::PRIMARY_POST_THEME,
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
            $validation = $this->validate($theme, $protectedTokens, $categoryTokens);
            if ($validation['valid']) {
                return [
                    'ok' => true,
                    'task' => GreplioAiTask::PRIMARY_POST_THEME,
                    'provider' => $result->provider,
                    'model' => $result->model,
                    'theme' => $theme,
                    'word_count' => GreplioSimpleGooglePostImagePromptCompiler::wordCount($theme),
                    'one_dominant_idea' => true,
                    'multiple_independent_ideas' => false,
                    'object_or_scene_present' => false,
                    'business_name_present' => false,
                    'category_duplication' => false,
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
        $system = 'You identify the ONE primary message that an accompanying image should visually support for a Google Business Profile post. '
            .'The category is provided separately, so the theme never describes the business category. '
            .'Return only one concise phrase of approximately 3-8 words in English, with no explanation. '
            .'Choose the main communication idea, not every secondary detail. Do not combine unrelated ideas with "and" merely because both appear in the post. '
            .'Do not include the business name, city/address, staff/customer identities, a photographic scene, an object or business premises. '
            .'The theme is MESSAGE, not SCENE.';
        if ($correction) {
            $system .= ' Your previous attempt failed deterministic validation. Fix exactly the reported problem: return ONE dominant visual message in 3-8 English words, with no business identity, no scene/roles, no isolated object, no category duplication and no joined independent ideas.';
        }

        return $system;
    }

    /**
     * @param  array<int, string>  $protectedTokens
     */
    private function userPrompt(string $postText, array $protectedTokens, bool $correction): string
    {
        $prompt = 'Read this Google Business Profile post and identify the ONE primary message that an accompanying image should visually support.'
            ."\n\nReturn one concise phrase of approximately 3-8 words."
            ."\n\nChoose the main communication idea, not every secondary detail."
            ."\n\nDo not combine unrelated ideas with \"and\" merely because both appear in the post."
            ."\n\nDo not include:\n- business name\n- city/address\n- staff/customer identities\n- a photographic scene\n- an object\n- business premises."
            ."\n\nThe category is provided separately, so do not spend the theme describing the business category."
            ."\n\nWrite the phrase in English."
            ."\n\nExamples:\nPost discussing party planning, feedback and checking details: \"planning a celebration\"\nPost thanking customers for patience during busy periods: \"patience during busy periods\"\nPost primarily appreciating feedback: \"customer feedback\"\nPost about current booking information: \"planning and booking a visit\"\nPost about requesting dental-care information before attending: \"planning dental care\""
            ."\n\nGoogle Post:\n".$postText;
        $forbidden = array_values(array_filter(array_map(
            fn (string $token): string => trim($token),
            $protectedTokens,
        )));
        if ($forbidden !== []) {
            $prompt .= "\n\nForbidden words that MUST NOT appear in your output: ".implode(', ', $forbidden).'.';
        }
        if ($correction) {
            $prompt .= "\n\nFix your previous output: return only the ONE dominant visual message, no business identity, no scene/roles, no isolated object, no category duplication and no joined independent ideas.";
        }

        return $prompt;
    }

    /**
     * @param  array<int, string>  $protectedTokens
     * @param  array<int, string>  $categoryTokens
     * @return array<string, mixed>
     */
    private function validate(string $theme, array $protectedTokens, array $categoryTokens): array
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
        if ($this->hasCategoryDuplication($lower, $categoryTokens)) {
            $errors[] = 'category_duplication';
        }
        if ($this->hasMultipleIndependentIdeas($lower)) {
            $errors[] = 'multiple_independent_ideas';
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'word_count' => $words,
            'business_name_present' => $this->containsProtectedToken($lower, $protectedTokens),
            'multiple_independent_ideas' => $this->hasMultipleIndependentIdeas($lower),
            'category_duplication' => $this->hasCategoryDuplication($lower, $categoryTokens),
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
            if ($normalized !== '' && mb_strlen($normalized) >= 3 && $this->containsWord($lower, $normalized)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $categoryTokens
     */
    private function hasCategoryDuplication(string $lower, array $categoryTokens): bool
    {
        foreach (array_filter($categoryTokens) as $token) {
            $normalized = mb_strtolower(trim((string) $token));
            if ($normalized !== '' && mb_strlen($normalized) >= 3 && str_contains($lower, $normalized)) {
                return true;
            }
        }

        return false;
    }

    private function hasMultipleIndependentIdeas(string $lower): bool
    {
        if (! str_contains($lower, ' and ') && ! str_contains($lower, ' & ') && ! str_contains($lower, ',')) {
            return false;
        }
        $hasPlanning = $this->hasAnyCue($lower, self::PLANNING_CUES);
        $hasExperience = $this->hasAnyCue($lower, self::EXPERIENCE_CUES);

        return $hasPlanning && $hasExperience;
    }

    /**
     * @param  array<int, string>  $cues
     */
    private function hasAnyCue(string $lower, array $cues): bool
    {
        foreach ($cues as $cue) {
            if (str_contains($lower, $cue)) {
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
        $text = preg_replace('/^(primary post theme|primary theme|post theme|theme)\s*[:—-]\s*/i', '', $text);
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
