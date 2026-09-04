<?php

namespace App\Services\Greplio\VisualSynthesis;

use App\Models\LocationSeoSuggestion;

/**
 * Step 20G — premium abstract/branded-editorial concept planner.
 *
 * Plans two premium concepts per post from the motif library + style family
 * rotation. Concepts are text-free visual art with topic cues, an explicit
 * TEXT_SAFE_AREA, an ABSTRACTION_LEVEL and a deterministic short headline.
 * People are optional, never the default.
 *
 * @return array<string, mixed>
 */
final class GreplioPremiumEditorialPlanner
{
    /**
     * @var array<string, array<int, string>>
     */
    private const STYLE_FAMILIES = [
        GreplioVisualMotifLibrary::FAMILY_CELEBRATION => ['CINEMATIC_ABSTRACT', 'LUXURY_GEOMETRIC'],
        GreplioVisualMotifLibrary::FAMILY_HOSPITALITY => ['TACTILE_STILL_LIFE', 'CINEMATIC_ABSTRACT'],
        GreplioVisualMotifLibrary::FAMILY_SERVICE_EXPERIENCE => ['TACTILE_STILL_LIFE', 'EDITORIAL_MINIMAL'],
        GreplioVisualMotifLibrary::FAMILY_CUSTOMER_FEEDBACK => ['SOFT_GRADIENT_EDITORIAL', 'PREMIUM_ILLUSTRATIVE'],
        GreplioVisualMotifLibrary::FAMILY_VISIT_PLANNING => ['LUXURY_GEOMETRIC', 'EDITORIAL_MINIMAL'],
        GreplioVisualMotifLibrary::FAMILY_PREVENTIVE_CARE => ['MATERIAL_MACRO', 'SOFT_GRADIENT_EDITORIAL'],
        GreplioVisualMotifLibrary::FAMILY_INTRODUCTION => ['SOFT_GRADIENT_EDITORIAL', 'EDITORIAL_MINIMAL'],
        GreplioVisualMotifLibrary::FAMILY_COMMUNITY => ['EDITORIAL_MINIMAL', 'PREMIUM_ILLUSTRATIVE'],
        GreplioVisualMotifLibrary::FAMILY_GENERAL => ['EDITORIAL_MINIMAL', 'CINEMATIC_ABSTRACT'],
    ];

    /**
     * @var array<string, string>
     */
    private const STYLE_PHRASES = [
        'EDITORIAL_MINIMAL' => 'refined minimal editorial design with generous negative space, soft directional light and a restrained palette',
        'CINEMATIC_ABSTRACT' => 'cinematic abstract composition with dramatic soft light, deep elegant shadows and refined blur',
        'TACTILE_STILL_LIFE' => 'tactile premium still-life detail with rich believable texture, macro materials and shallow depth',
        'LUXURY_GEOMETRIC' => 'luxury geometric editorial composition with precise arcs, clean planes and elegant reflections',
        'SOFT_GRADIENT_EDITORIAL' => 'soft gradient editorial background with smooth tonal transitions and floating refined light forms',
        'MATERIAL_MACRO' => 'material macro composition of water, gloss and clean texture in soft morning light',
        'PREMIUM_ILLUSTRATIVE' => 'premium painterly editorial illustration with refined layered shapes and muted depth',
    ];

    public function plan(
        LocationSeoSuggestion $post,
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        string $motifFamily,
    ): array {
        $library = app(GreplioVisualMotifLibrary::class)->motifsFor($motifFamily);
        $styleKeys = self::STYLE_FAMILIES[$motifFamily] ?? self::STYLE_FAMILIES[GreplioVisualMotifLibrary::FAMILY_GENERAL];
        $seed = abs(crc32($this->contentSeed($post)));
        if (($seed % 2) === 1) {
            $styleKeys = array_reverse($styleKeys);
        }
        $headline = $this->headlineFor($kernel, $motifFamily);
        $palette = $this->paletteFor($kernel, $dna, (string) ($library['palette_hint'] ?? ''));
        $concepts = [];

        foreach (array_values($styleKeys) as $index => $styleKey) {
            $concepts[] = [
                'id' => chr(65 + $index),
                'motif_family' => $motifFamily,
                'style_family' => $styleKey,
                'style_phrase' => self::STYLE_PHRASES[$styleKey] ?? self::STYLE_PHRASES['EDITORIAL_MINIMAL'],
                'safe_motifs' => array_values((array) ($library['safe_motifs'] ?? [])),
                'safe_materials' => array_values((array) ($library['safe_materials'] ?? [])),
                'safe_actions' => array_values((array) ($library['safe_actions'] ?? [])),
                'visual_energy' => (string) ($library['visual_energy'] ?? 'MEDIUM'),
                'abstraction_level' => (string) ($library['abstraction_level'] ?? 'MEDIUM'),
                'unsafe_literal_interpretations' => array_values((array) ($library['unsafe_literal_interpretations'] ?? [])),
                'text_safe_area' => $index === 0 ? 'BOTTOM' : 'RIGHT',
                'layout' => $index === 0 ? 'FOCAL_TOP_TEXT_BOTTOM' : 'FOCAL_LEFT_TEXT_RIGHT',
                'unique_visual_idea' => $this->uniqueIdeaFor($kernel, $motifFamily, $styleKey),
                'headline' => $headline,
                'headline_source' => $this->headlineSource($kernel, $motifFamily),
                'palette' => $palette,
            ];
        }

        return [
            'concepts' => $concepts,
            'family' => $motifFamily,
            'style_rotation' => $styleKeys,
            'headline' => $headline,
            'palette' => $palette,
        ];
    }

    public function headlineFor(GreplioVisualSemanticKernel $kernel, string $motifFamily): string
    {
        $ro = $kernel->language === 'ro';
        $map = match ($motifFamily) {
            GreplioVisualMotifLibrary::FAMILY_CELEBRATION => $ro ? 'Planifică celebrarea ta' : 'Plan Your Celebration',
            GreplioVisualMotifLibrary::FAMILY_CUSTOMER_FEEDBACK => $ro ? 'Feedback-ul tău contează' : 'Your Feedback Matters',
            GreplioVisualMotifLibrary::FAMILY_PREVENTIVE_CARE => $ro ? 'Îngrijire dentară în septembrie' : 'September Dental Care',
            GreplioVisualMotifLibrary::FAMILY_VISIT_PLANNING => $ro ? 'Planifică-ți vizita' : 'Planning Your Visit',
            GreplioVisualMotifLibrary::FAMILY_SERVICE_EXPERIENCE => $ro ? 'Vă mulțumim pentru răbdare' : 'Thank You for Your Patience',
            GreplioVisualMotifLibrary::FAMILY_HOSPITALITY => $ro ? 'O primire călduroasă' : 'A Warm Welcome',
            GreplioVisualMotifLibrary::FAMILY_INTRODUCTION => $ro ? 'Bine ați venit' : 'A Warm Welcome',
            default => $ro ? 'Bun venit' : 'Welcome',
        };

        return $map;
    }

    private function headlineSource(GreplioVisualSemanticKernel $kernel, string $motifFamily): string
    {
        return 'derived from post semantic kernel (direction '.$kernel->direction.', family '.$motifFamily.')';
    }

    private function uniqueIdeaFor(GreplioVisualSemanticKernel $kernel, string $motifFamily, string $styleKey): string
    {
        $idea = match ($motifFamily) {
            GreplioVisualMotifLibrary::FAMILY_CELEBRATION => 'abstract celebration preparation: ribbons, warm event-light bokeh and elegant place-setting geometry without any venue',
            GreplioVisualMotifLibrary::FAMILY_SERVICE_EXPERIENCE => 'warm hospitality rhythm and layered service detail expressing care and patience without any venue or staff',
            GreplioVisualMotifLibrary::FAMILY_CUSTOMER_FEEDBACK => 'layered conversation geometry expressing listening and exchange without customers or messages',
            GreplioVisualMotifLibrary::FAMILY_VISIT_PLANNING => 'organized planning rhythm and structured light suggesting an easy, prepared visit without text or UI',
            GreplioVisualMotifLibrary::FAMILY_PREVENTIVE_CARE => 'fresh white-and-mint oral-care concept with water forms and a subtle smile arc, no clinic',
            GreplioVisualMotifLibrary::FAMILY_HOSPITALITY => 'warm layered hospitality materials and open light expressing a prepared welcome without venue or people',
            GreplioVisualMotifLibrary::FAMILY_INTRODUCTION => 'open inviting light shapes expressing a warm category-level welcome without a storefront',
            default => 'premium abstract expression of '.$kernel->primaryIdea.' with visible topic cues',
        };

        return $idea.' — rendered in '.$styleKey.' style, no people by default, visual art only.';
    }

    private function paletteFor(GreplioVisualSemanticKernel $kernel, GreplioBusinessVisualDna $dna, string $hint): array
    {
        return [
            'source' => 'AI_STYLE_PALETTE (not persisted as official brand colors)',
            'hint' => $hint,
            'warmth' => $dna->warmth,
            'season' => $kernel->season,
        ];
    }

    private function contentSeed(LocationSeoSuggestion $post): string
    {
        return implode('|', array_filter([
            (string) $post->title,
            (string) $post->suggested_post_text,
        ], fn (string $part): bool => trim($part) !== ''));
    }
}
