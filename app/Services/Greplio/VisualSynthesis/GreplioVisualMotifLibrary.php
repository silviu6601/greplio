<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20G — semantic motif library.
 *
 * Motifs are keyed by POST INTENT (never by hard-coded business names).
 * Premium conceptual/abstract visuals must still carry a topic cue: each
 * family returns SAFE_MOTIFS, SAFE_MATERIALS, SAFE_ACTIONS, VISUAL_ENERGY,
 * ABSTRACTION_LEVEL and UNSAFE_LITERAL_INTERPRETATIONS.
 *
 * @return array{family: string, safe_motifs: array<int, string>, safe_materials: array<int, string>, safe_actions: array<int, string>, visual_energy: string, abstraction_level: string, unsafe_literal_interpretations: array<int, string>, palette_hint: string}
 */
final class GreplioVisualMotifLibrary
{
    public const FAMILY_CELEBRATION = 'CELEBRATION';

    public const FAMILY_HOSPITALITY = 'HOSPITALITY';

    public const FAMILY_SERVICE_EXPERIENCE = 'SERVICE_EXPERIENCE';

    public const FAMILY_CUSTOMER_FEEDBACK = 'CUSTOMER_FEEDBACK';

    public const FAMILY_VISIT_PLANNING = 'VISIT_PLANNING';

    public const FAMILY_PREVENTIVE_CARE = 'PREVENTIVE_CARE';

    public const FAMILY_INTRODUCTION = 'INTRODUCTION';

    public const FAMILY_COMMUNITY = 'COMMUNITY';

    public const FAMILY_GENERAL = 'GENERAL';

    /**
     * @return array<int, string>
     */
    public function families(): array
    {
        return [
            self::FAMILY_CELEBRATION,
            self::FAMILY_HOSPITALITY,
            self::FAMILY_SERVICE_EXPERIENCE,
            self::FAMILY_CUSTOMER_FEEDBACK,
            self::FAMILY_VISIT_PLANNING,
            self::FAMILY_PREVENTIVE_CARE,
            self::FAMILY_INTRODUCTION,
            self::FAMILY_COMMUNITY,
            self::FAMILY_GENERAL,
        ];
    }

    public function motifsFor(string $family): array
    {
        $definitions = $this->definitions();

        return $definitions[$family] ?? $definitions[self::FAMILY_GENERAL];
    }

    /**
     * Deterministic intent resolution from the semantic kernel + post text.
     */
    public function resolveFamily(GreplioVisualSemanticKernel $kernel, string $text): string
    {
        $haystack = mb_strtolower($text);
        $direction = $kernel->direction;

        if ($direction === GreplioVisualSemanticKernelService::DIRECTION_CELEBRATION_PLANNING
            || preg_match('/\b(party|parties|celebrat|event|petrecer|sărbător)\b/u', $haystack) === 1) {
            return self::FAMILY_CELEBRATION;
        }
        if ($direction === GreplioVisualSemanticKernelService::DIRECTION_ORAL_WELLNESS) {
            return self::FAMILY_PREVENTIVE_CARE;
        }
        if ($direction === GreplioVisualSemanticKernelService::DIRECTION_WELCOME_INTRO) {
            return self::FAMILY_INTRODUCTION;
        }
        if (preg_match('/booking|book|reservation|visit planning|current visit|current information|planificarea vizitei|rezerv|programa|visit and booking/i', $haystack) === 1) {
            return self::FAMILY_VISIT_PLANNING;
        }
        if (preg_match('/wait|așteptare|asteptare|timpul de așteptare|timp|perioadele aglomerate|busy periods/i', $haystack) === 1) {
            return self::FAMILY_SERVICE_EXPERIENCE;
        }
        if (preg_match('/feedback|recenzii|review|părere|părerea|feedbackul|feedback-ul|mulțumim|multumim/i', $haystack) === 1) {
            return self::FAMILY_CUSTOMER_FEEDBACK;
        }
        if (in_array($direction, [
            GreplioVisualSemanticKernelService::DIRECTION_HOSPITALITY_SOCIAL,
            GreplioVisualSemanticKernelService::DIRECTION_DINING_SOCIAL,
        ], true)) {
            return self::FAMILY_HOSPITALITY;
        }
        if ($direction === GreplioVisualSemanticKernelService::DIRECTION_LOCAL_COMMUNITY) {
            return self::FAMILY_COMMUNITY;
        }

        return self::FAMILY_GENERAL;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        return [
            self::FAMILY_CELEBRATION => [
                'family' => self::FAMILY_CELEBRATION,
                'safe_motifs' => ['warm event-light bokeh', 'ribbons and abstract confetti-like forms', 'elegant place-setting fragments', 'glass reflections', 'celebration glow'],
                'safe_materials' => ['silk ribbon', 'glass', 'soft matte paper', 'warm light'],
                'safe_actions' => ['arranging', 'light catching on surfaces', 'preparing an elegant space'],
                'visual_energy' => 'MEDIUM-HIGH',
                'abstraction_level' => 'MEDIUM',
                'unsafe_literal_interpretations' => ['specific cocktail or drink', 'recognizable venue', 'rooftop or skyline', 'business interior', 'people as default'],
                'palette_hint' => 'deep charcoal, champagne, warm amber highlights',
            ],
            self::FAMILY_HOSPITALITY => [
                'family' => self::FAMILY_HOSPITALITY,
                'safe_motifs' => ['layered warm textiles', 'prepared table fragments', 'open gesture shapes', 'soft reflections', 'careful arrangement'],
                'safe_materials' => ['linen', 'glass', 'ceramic', 'warm light'],
                'safe_actions' => ['setting', 'welcoming through light', 'layering materials'],
                'visual_energy' => 'MEDIUM',
                'abstraction_level' => 'MEDIUM',
                'unsafe_literal_interpretations' => ['wide fake restaurant interior', 'staff or uniforms', 'specific dish or drink', 'actual venue'],
                'palette_hint' => 'warm ivory, terracotta, deep espresso',
            ],
            self::FAMILY_SERVICE_EXPERIENCE => [
                'family' => self::FAMILY_SERVICE_EXPERIENCE,
                'safe_motifs' => ['warm hospitality rhythm lines', 'layered service shapes', 'soft time/flow arcs', 'prepared detail fragments'],
                'safe_materials' => ['glass', 'linen', 'soft metal', 'warm light'],
                'safe_actions' => ['flowing', 'organizing', 'attending through abstract gesture'],
                'visual_energy' => 'MEDIUM',
                'abstraction_level' => 'MEDIUM-HIGH',
                'unsafe_literal_interpretations' => ['actual venue', 'staff identity', 'queue or waiting room', 'specific product'],
                'palette_hint' => 'warm greige, soft gold, deep olive',
            ],
            self::FAMILY_CUSTOMER_FEEDBACK => [
                'family' => self::FAMILY_CUSTOMER_FEEDBACK,
                'safe_motifs' => ['layered speech-shape geometry', 'two-way conversational rhythm', 'soft overlapping shapes', 'directional curves'],
                'safe_materials' => ['paper', 'light', 'soft color fields'],
                'safe_actions' => ['exchanging', 'listening', 'shaping a conversation'],
                'visual_energy' => 'MEDIUM',
                'abstraction_level' => 'HIGH',
                'unsafe_literal_interpretations' => ['fake customer or testimonial', 'fake review stars', 'readable messages', 'social-media chat bubbles'],
                'palette_hint' => 'deep teal, warm cream, muted coral accent',
            ],
            self::FAMILY_VISIT_PLANNING => [
                'family' => self::FAMILY_VISIT_PLANNING,
                'safe_motifs' => ['organized planning rhythm', 'reservation detail fragments', 'structured light paths', 'calendar-free scheduling geometry'],
                'safe_materials' => ['paper', 'fine metal', 'glass', 'soft light'],
                'safe_actions' => ['organizing', 'sequencing', 'preparing a visit'],
                'visual_energy' => 'LOW-MEDIUM',
                'abstraction_level' => 'MEDIUM-HIGH',
                'unsafe_literal_interpretations' => ['readable text or calendar', 'branded booking UI', 'actual venue'],
                'palette_hint' => 'steel blue, warm white, soft gold',
            ],
            self::FAMILY_PREVENTIVE_CARE => [
                'family' => self::FAMILY_PREVENTIVE_CARE,
                'safe_motifs' => ['fresh water forms', 'white and mint soft shapes', 'subtle smile arc', 'clean morning light', 'soft enamel-like curves', 'toothbrush detail'],
                'safe_materials' => ['water', 'gloss', 'white ceramic', 'soft mint textiles'],
                'safe_actions' => ['rinsing', 'refreshing', 'caring in clean morning light'],
                'visual_energy' => 'LOW',
                'abstraction_level' => 'MEDIUM',
                'unsafe_literal_interpretations' => ['clinic', 'dentist or patient', 'dental chair', 'tools or procedure', 'before/after'],
                'palette_hint' => 'clean white, mint, pale aqua',
            ],
            self::FAMILY_INTRODUCTION => [
                'family' => self::FAMILY_INTRODUCTION,
                'safe_motifs' => ['open light shapes', 'welcoming layered space', 'abstract doorway glow', 'warm invitation geometry'],
                'safe_materials' => ['light', 'glass', 'soft fabric'],
                'safe_actions' => ['opening', 'welcoming', 'inviting'],
                'visual_energy' => 'MEDIUM',
                'abstraction_level' => 'MEDIUM-HIGH',
                'unsafe_literal_interpretations' => ['storefront', 'real interior', 'people portrait'],
                'palette_hint' => 'warm cream, amber, deep neutral',
            ],
            self::FAMILY_COMMUNITY => [
                'family' => self::FAMILY_COMMUNITY,
                'safe_motifs' => ['seasonal light', 'layered community shapes', 'subtle gathering geometry'],
                'safe_materials' => ['natural fiber', 'warm light', 'paper'],
                'safe_actions' => ['gathering', 'connecting'],
                'visual_energy' => 'MEDIUM',
                'abstraction_level' => 'MEDIUM',
                'unsafe_literal_interpretations' => ['street names', 'landmarks', 'identifiable places'],
                'palette_hint' => 'autumn ochre, warm grey, cream',
            ],
            self::FAMILY_GENERAL => [
                'family' => self::FAMILY_GENERAL,
                'safe_motifs' => ['premium light geometry', 'layered neutral shapes', 'refined depth'],
                'safe_materials' => ['glass', 'paper', 'soft light'],
                'safe_actions' => ['shaping', 'organizing', 'refreshing'],
                'visual_energy' => 'MEDIUM',
                'abstraction_level' => 'MEDIUM',
                'unsafe_literal_interpretations' => ['random abstract art', 'fake business scene'],
                'palette_hint' => 'warm neutral, soft charcoal, restrained accent',
            ],
        ];
    }
}
