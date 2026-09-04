<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20E — visual semantic hook extraction.
 *
 * Deterministic, provider-free. A visual hook must answer "what is
 * happening / what object-action-relationship makes this image about THIS
 * post?" Adjectives (professional, friendly, premium, warm, welcoming,
 * quality) are style/emotion attributes and are rejected as hooks.
 */
final class GreplioVisualSemanticHookService
{
    /**
     * @var array<int, string>
     */
    private const ADJECTIVE_ONLY_TOKENS = [
        'professional', 'friendly', 'premium', 'warm', 'welcoming', 'quality',
        'approachable', 'beautiful', 'elegant', 'modern', 'luxurious', 'happy',
        'smiling', 'social', 'genuine', 'positive',
    ];

    /**
     * Action/object words that make a hook visual.
     *
     * @var array<int, string>
     */
    private const VISUAL_ACTION_TOKENS = [
        'arrang', 'arrange', 'set', 'setting', 'prepare', 'preparing', 'prep',
        'brush', 'brushing', 'rinse', 'table', 'lighting', 'decor', 'hands',
        'sink', 'meal', 'plate', 'glass', 'toothbrush', 'water', 'welcome',
        'arrival', 'gesture', 'lighted', 'doorway', 'evening', 'room',
        'space', 'inviting', 'action', 'moment', 'layout', 'setup', 'place',
        'festive', 'celebrat', 'guests', 'shared', 'pour', 'served',
        'morning', 'routine', 'ritual', 'counter', 'lounge', 'atmosphere',
    ];

    public function hookFor(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
    ): GreplioVisualSemanticHook {
        $spec = $this->specFor($kernel->direction, $kernel, $envelope);

        return new GreplioVisualSemanticHook(
            direction: $kernel->direction,
            primaryHook: $spec['hook'],
            secondaryAnchors: $spec['anchors'],
            mustBeVisible: $spec['mustBeVisible'],
            mustNotDominate: $spec['mustNotDominate'],
            realityRisk: $spec['risk'],
            uniqueIdeaTemplate: $spec['uniqueIdea'],
        );
    }

    /**
     * Adjective-only descriptions are never visual hooks.
     */
    public function isVisualHook(string $hook): bool
    {
        $haystack = mb_strtolower($hook);
        $adjectives = array_filter(
            self::ADJECTIVE_ONLY_TOKENS,
            fn (string $token): bool => preg_match('/\b'.preg_quote($token, '/').'/u', $haystack) === 1,
        );
        $actions = array_filter(
            self::VISUAL_ACTION_TOKENS,
            fn (string $token): bool => str_contains($haystack, $token),
        );

        return $actions !== [] && (count($actions) >= 2 || str_word_count($hook) >= 6);
    }

    /**
     * @return array{hook: string, anchors: array<int, string>, mustBeVisible: array<int, string>, mustNotDominate: array<int, string>, risk: string, uniqueIdea: string}
     */
    private function specFor(
        string $direction,
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
    ): array {
        return match ($direction) {
            GreplioVisualSemanticKernelService::DIRECTION_CELEBRATION_PLANNING => [
                'hook' => 'visible celebration preparation: an event table or celebration space being arranged or set with occasion cues, or a festive gathering where the celebration is visibly underway',
                'anchors' => ['event setup', 'place settings', 'festive lighting or occasion decor', 'planning in motion', 'social celebration'],
                'mustBeVisible' => [
                    'hands arranging neutral event decor or place settings',
                    'or festive occasion lighting/decor in the frame',
                    'or guests engaged in an explicit celebration moment (not merely holding drinks)',
                ],
                'mustNotDominate' => ['alcohol product focus', 'bar counter', 'venue identity', 'signage', 'readable text'],
                'risk' => 'MODERATE',
                'uniqueIdea' => 'hands arranging an elegant neutral event table before guests arrive',
            ],
            GreplioVisualSemanticKernelService::DIRECTION_HOSPITALITY_SOCIAL,
            GreplioVisualSemanticKernelService::DIRECTION_DINING_SOCIAL => [
                'hook' => 'a visible hospitality action: table readiness, an arrival interaction, a welcoming gesture, or shared-table food context',
                'anchors' => ['table readiness', 'welcome gesture', 'arrival interaction', 'shared meal context', 'prepared experience'],
                'mustBeVisible' => [
                    'a concrete hospitality action (table being set, water poured, guests arriving to a prepared table)',
                    'or a shared table with food/tableware clearly present',
                    'people may appear but never alone as the whole idea',
                ],
                'mustNotDominate' => ['staff identity', 'uniforms', 'venue interior identity', 'menu', 'branding', 'alcohol product focus'],
                'risk' => 'MODERATE',
                'uniqueIdea' => 'a prepared evening table with a warm hospitality moment unfolding',
            ],
            GreplioVisualSemanticKernelService::DIRECTION_WELCOME_INTRO => [
                'hook' => 'an open, inviting category-level space or activity that communicates the kind of place this is, with no identity',
                'anchors' => ['open inviting space', 'warm evening atmosphere', 'category-level activity', 'first-visit welcome'],
                'mustBeVisible' => [
                    'a recognizable category-level purpose (inviting lounge/eatery table mood) through light, space and activity',
                    'no storefront, sign, logo or readable text',
                ],
                'mustNotDominate' => ['a random person portrait', 'business signage', 'venue identity'],
                'risk' => 'HIGH',
                'uniqueIdea' => 'an inviting interior scene with warm light and an open table welcoming a first visit',
            ],
            GreplioVisualSemanticKernelService::DIRECTION_ORAL_WELLNESS => [
                'hook' => 'an everyday oral-care ritual that is visibly dental: brushing or rinsing with a toothbrush and water, plus a natural post-care smile',
                'anchors' => ['toothbrush', 'water rinse', 'morning routine', 'natural smile after care'],
                'mustBeVisible' => [
                    'oral-care objects or action clearly present (toothbrush in hand or beside a sink)',
                    'and/or a natural smile in a home-care context',
                ],
                'mustNotDominate' => ['clinic', 'dental equipment', 'clinical staff', 'treatment scene', 'before/after'],
                'risk' => 'LOW',
                'uniqueIdea' => 'morning oral-care routine with toothbrush and water in clean home light',
            ],
            GreplioVisualSemanticKernelService::DIRECTION_LOCAL_COMMUNITY => [
                'hook' => 'a recognizable everyday community/local activity happening in an anonymous seasonal setting',
                'anchors' => ['everyday community activity', 'seasonal light', 'local welcome'],
                'mustBeVisible' => ['a concrete everyday activity (greeting, walking together, neighborhood chore) with seasonal context'],
                'mustNotDominate' => ['street names', 'landmarks', 'business signage'],
                'risk' => 'LOW',
                'uniqueIdea' => 'everyday people sharing a seasonal neighborhood moment',
            ],
            default => [
                'hook' => 'a concrete everyday action tied to the service benefit, shown through a recognizable object/activity detail',
                'anchors' => ['everyday action', 'service benefit', 'approachable detail'],
                'mustBeVisible' => ['an action or object that directly stands for the benefit (not only a smiling person)'],
                'mustNotDominate' => ['generic portrait', 'business identity'],
                'risk' => 'MODERATE',
                'uniqueIdea' => 'a concrete everyday action that visually represents the post benefit',
            ],
        };
    }
}
