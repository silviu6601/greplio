<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\GoogleContentManagerVisualServices;

/**
 * Step 20D — visual DNA extraction.
 *
 * Style is derived ONLY from approved business/location visual settings and
 * known style vocabulary. Content terms, venue geometry, names and addresses
 * can never reach the DNA: unknown words are dropped, never copied.
 */
final class GreplioBusinessVisualDnaService
{
    /**
     * Style vocabulary whitelist — the only source of DNA adjectives.
     *
     * @var array<int, string>
     */
    private const STYLE_WORDS = [
        'warm', 'cool', 'bright', 'airy', 'natural', 'modern', 'professional',
        'cozy', 'cosy', 'premium', 'luxury', 'minimal', 'editorial', 'dark',
        'moody', 'fresh', 'soft', 'light', 'daylight', 'contemporary',
        'polished', 'elegant', 'sophisticated', 'clean', 'friendly', 'calm',
        'candid', 'vibrant', 'muted',
    ];

    /**
     * Allowed palette hints (never raw hex or brand names).
     *
     * @var array<int, string>
     */
    private const PALETTE_HINTS = [
        'cream', 'ivory', 'beige', 'terracotta', 'clay', 'gold', 'navy',
        'blue', 'teal', 'sage', 'green', 'olive', 'blush', 'rose', 'sand',
        'charcoal', 'grey', 'gray', 'white', 'neutral', 'pastel', 'coral',
        'amber', 'rust', 'umber',
    ];

    public function __construct(
        private readonly GoogleContentManagerVisualServices $visualServices,
    ) {}

    public function dnaFor(LocationSeoSuggestion $post): GreplioBusinessVisualDna
    {
        $tenant = Tenant::query()->find($post->tenant_id);
        $profile = $tenant !== null
            ? $this->visualServices->businessProfile($tenant)
            : ['visual_style' => 'Warm and professional', 'image_tone' => 'Natural and welcoming', 'preferred_composition' => 'Editorial lifestyle', 'brand_color_hints' => [], 'people_policy' => 'natural_lifestyle', 'environment_policy' => 'neutral'];
        $location = $post->location;
        $override = $location !== null ? $this->visualServices->locationOverride($location) : [];

        $styleTokens = $this->styleTokens([
            (string) ($profile['visual_style'] ?? ''),
            (string) ($profile['image_tone'] ?? ''),
            (string) ($override['mood'] ?? ''),
            (string) ($override['environment'] ?? ''),
            (string) ($override['notes'] ?? ''),
        ]);
        $composition = mb_strtolower((string) ($profile['preferred_composition'] ?? 'Editorial lifestyle'));
        $paletteHints = array_values(array_intersect(
            array_map('strtolower', array_map('strval', (array) ($profile['brand_color_hints'] ?? []))),
            self::PALETTE_HINTS,
        ));
        $premium = $this->premiumLevel($styleTokens, $composition);
        $energy = $this->energyLevel($styleTokens, $composition);

        return new GreplioBusinessVisualDna(
            lightingStyle: $this->lighting($styleTokens),
            warmth: in_array('warm', $styleTokens, true)
                ? 'warm'
                : (in_array('cool', $styleTokens, true) ? 'cool' : 'neutral-warm'),
            colorPalette: $this->palette($paletteHints),
            saturation: in_array('muted', $styleTokens, true)
                ? 'softly muted'
                : (in_array('vibrant', $styleTokens, true) ? 'naturally vibrant' : 'natural'),
            contrast: $this->contrast($styleTokens),
            photographyGenre: $this->genre($composition),
            compositionStyle: $this->compositionStyle($composition),
            cameraDistance: $this->cameraDistance($composition),
            depthOfField: $this->depthOfField($composition, $styleTokens),
            visualDensity: in_array('minimal', $styleTokens, true)
                ? 'airy and minimal'
                : ($energy === 'ENERGETIC' ? 'lively but uncluttered' : 'balanced and uncluttered'),
            energyVsMinimal: $energy === 'ENERGETIC'
                ? 'energetic-social'
                : ($energy === 'MINIMAL' ? 'calm-minimal' : 'balanced-social'),
            premiumVsCasual: $premium,
            styleSourceNote: 'Style-only mapping from BrandVoiceSetting visual fields and location visual mood; no content, identity or geometry copied.',
        );
    }

    /**
     * @param  array<int, string>  $sources
     * @return array<int, string>
     */
    private function styleTokens(array $sources): array
    {
        $words = preg_split('/[\s,.\-–—:;()\/]+/u', mb_strtolower(implode(' ', $sources))) ?: [];
        $tokens = array_values(array_intersect($words, self::STYLE_WORDS));

        return array_values(array_unique($tokens));
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function lighting(array $tokens): string
    {
        if (array_intersect($tokens, ['bright', 'airy', 'daylight', 'light', 'fresh']) !== []) {
            return 'bright airy natural light with soft believable shadows';
        }
        if (array_intersect($tokens, ['dark', 'moody']) !== []) {
            return 'soft directional evening light with gentle moody falloff';
        }

        return 'soft believable natural light';
    }

    /**
     * @param  array<int, string>  $hints
     */
    private function palette(array $hints): string
    {
        if ($hints === []) {
            return 'soft neutral palette with warm natural tones';
        }

        return 'neutral base with restrained '.implode('-', array_slice($hints, 0, 2)).' accents';
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function contrast(array $tokens): string
    {
        if (array_intersect($tokens, ['dark', 'moody', 'elegant', 'sophisticated']) !== []) {
            return 'refined natural contrast';
        }

        return 'soft natural contrast';
    }

    private function genre(string $composition): string
    {
        if (str_contains($composition, 'portrait')) {
            return 'premium editorial lifestyle portrait photography';
        }
        if (str_contains($composition, 'minimal') || str_contains($composition, 'clean')) {
            return 'clean contemporary commercial photography';
        }

        return 'premium editorial lifestyle photography';
    }

    private function compositionStyle(string $composition): string
    {
        if (str_contains($composition, 'portrait')) {
            return 'simple centered framing with intentional negative space';
        }
        if (str_contains($composition, 'minimal') || str_contains($composition, 'clean')) {
            return 'minimal balanced framing with generous negative space';
        }

        return 'candid editorial framing with clear focal subject and intentional negative space';
    }

    private function cameraDistance(string $composition): string
    {
        if (str_contains($composition, 'portrait')) {
            return 'close';
        }
        if (str_contains($composition, 'minimal')) {
            return 'medium';
        }

        return 'close-medium';
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function depthOfField(string $composition, array $tokens): string
    {
        if (array_intersect($tokens, ['dark', 'moody']) !== [] || str_contains($composition, 'portrait')) {
            return 'shallow natural depth of field';
        }

        return 'natural soft depth of field';
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function premiumLevel(array $tokens, string $composition): string
    {
        if (array_intersect($tokens, ['premium', 'luxury', 'elegant', 'sophisticated']) !== []) {
            return 'premium commercial';
        }
        if (str_contains($composition, 'editorial')) {
            return 'polished commercial-editorial';
        }

        return 'polished commercial';
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function energyLevel(array $tokens, string $composition): string
    {
        if (array_intersect($tokens, ['vibrant', 'fresh']) !== []) {
            return 'ENERGETIC';
        }
        if (array_intersect($tokens, ['minimal', 'calm']) !== []) {
            return 'MINIMAL';
        }

        return 'BALANCED';
    }
}
