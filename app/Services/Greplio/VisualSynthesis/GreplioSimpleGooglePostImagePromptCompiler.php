<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20I — simple prompt experiment compiler (V1).
 *
 * This compiler deliberately does NOT interpret the Google Post. It only
 * wraps the unchanged customer-facing post text with a small, stable
 * quality/truth instruction so gpt-image-2 chooses the photographic scene
 * itself. No semantic kernel, motif library, palette, season, abstraction
 * level, representation mode, visual DNA or typography-safe-area framing is
 * injected.
 */
final class GreplioSimpleGooglePostImagePromptCompiler
{
    public const PROMPT_VERSION = 'STEP20I_SIMPLE_V1';

    public const POST_PLACEHOLDER = '{{POST_TEXT}}';

    public const TEMPLATE = <<<'PROMPT'
Create a professional, high-quality realistic photograph for the Google
Business Profile post below.

The image should clearly and naturally relate to the subject and message of
the post. Choose the most appropriate photographic scene yourself.

Keep the image generic about the actual business: do not depict identifiable
business premises, actual staff or customers, business signage or logos,
unique interiors or exteriors, exact products or menu items, or distinctive
location details that could make the image appear to be a real photograph of
this specific business.

Use a natural, believable setting appropriate to the topic. The result should
look like authentic premium editorial photography, not abstract art,
illustration, a graphic design, or a generic posed stock photo.

Do not include readable text in the image.

The business name and geographic names in the post are context only. Do not
attempt to recreate that specific business or location.

Google Post:

{{POST_TEXT}}
PROMPT;

    /**
     * Wrap the exact post text with the base instruction. No other content
     * is added.
     */
    public function compile(string $postText): string
    {
        return trim(str_replace(self::POST_PLACEHOLDER, trim($postText), self::TEMPLATE));
    }

    /**
     * Word count of the fixed wrapper (placeholder content excluded).
     */
    public function baseInstructionWords(): int
    {
        return self::wordCount(str_replace(self::POST_PLACEHOLDER, '', self::TEMPLATE));
    }

    public static function wordCount(string $text): int
    {
        $words = preg_split('/\s+/', trim($text));

        return count(array_filter(is_array($words) ? $words : [], fn (string $word): bool => $word !== ''));
    }
}
