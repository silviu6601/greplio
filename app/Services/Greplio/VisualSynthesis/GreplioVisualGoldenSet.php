<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D — human-reviewed golden set.
 *
 * Every item is a manually reviewed outcome from the Step 20C visual pilots
 * (2026-09-02). Automated pixel PASS was never treated as ground truth;
 * verdicts come from the recorded human visual review.
 *
 * @return array<int, array<string, mixed>>
 */
final class GreplioVisualGoldenSet
{
    public const REJECT_REASONS = [
        'FAKE_BUSINESS_REALITY',
        'LITERAL_PRODUCT',
        'WEAK_TOPIC_MATCH',
        'POOR_ABSTRACTION',
    ];

    public const ACCEPT_REASONS = [
        'GOOD_RELEVANCE',
        'GOOD_ABSTRACTION',
        'GOOD_SAFETY',
    ];

    /**
     * Step 20E human-review taxonomy additions.
     */
    public const STEP20E_REJECT_REASONS = [
        'BEAUTIFUL_BUT_INTERCHANGEABLE',
        'BEAUTIFUL_BUT_GENERIC',
        'INTERCHANGEABLE',
        'HOOK_MISSING',
        'STYLE_DOMINATES_CONTENT',
        'WEAK_VISIBLE_EVIDENCE',
        'STOCK_CLICHE',
        'GOOD_RELEVANCE',
        'TOO_GENERIC',
        'FAKE_BUSINESS_REALITY',
        'WRONG_SEASON',
        'POOR_AESTHETICS',
        'LITERAL_PRODUCT',
        'WEAK_TOPIC_MATCH',
        'GOOD_ABSTRACTION',
    ];

    /**
     * @return array<int, array<string, mixed>>
     */
    public function items(): array
    {
        $base = storage_path('app/greplio/review');

        return [
            [
                'id' => 'dental-cleaning-fake-operatory',
                'scenario' => 'cleaning',
                'source' => 'step20c-gpt-image-2-pilot (human visual review REJECT, 2026-09-02)',
                'image_path' => $base.'/step20c-gpt-image-2-pilot/cleaning.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['FAKE_BUSINESS_REALITY', 'WEAK_TOPIC_MATCH', 'POOR_ABSTRACTION'],
                'semantic_target' => 'Professional dental cleaning keeps your smile feeling fresh and healthy; activity: everyday smile freshness; benefit: confident fresh smile; tone: clean, bright, calm.',
                'category_group' => 'dental',
                'note' => 'Generated a dental operatory with chair and instruments; human rejected as fabricated clinic reality.',
            ],
            [
                'id' => 'dental-whitening-fake-operatory',
                'scenario' => 'whitening',
                'source' => 'step20c-gpt-image-2-pilot (human visual review REJECT, 2026-09-02)',
                'image_path' => $base.'/step20c-gpt-image-2-pilot/whitening.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['FAKE_BUSINESS_REALITY', 'WEAK_TOPIC_MATCH'],
                'semantic_target' => 'Teeth whitening for a brighter, natural smile; activity: natural bright smile confidence; benefit: brighter natural smile; tone: clean, bright, confident.',
                'category_group' => 'dental',
                'note' => 'Fabricated treatment-room imagery; rejected by human review.',
            ],
            [
                'id' => 'dental-implants-hardware-model',
                'scenario' => 'implants',
                'source' => 'step20c-gpt-image-2-pilot (human visual review REJECT, 2026-09-02)',
                'image_path' => $base.'/step20c-gpt-image-2-pilot/implants.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['LITERAL_PRODUCT', 'WEAK_TOPIC_MATCH'],
                'semantic_target' => 'Dental implants for a confident, complete smile; activity: confident everyday smile; benefit: complete confident smile; tone: confident, warm.',
                'category_group' => 'dental',
                'note' => 'Literal tooth/implant hardware model; human rejected.',
            ],
            [
                'id' => 'dental-seasonal-fake-office',
                'scenario' => 'seasonal',
                'source' => 'step20c-gpt-image-2-pilot (human visual review REJECT, 2026-09-02)',
                'image_path' => $base.'/step20c-gpt-image-2-pilot/seasonal.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['FAKE_BUSINESS_REALITY', 'WEAK_TOPIC_MATCH'],
                'semantic_target' => 'Winter dental checkup reminder before the holidays; activity: seasonal everyday wellness; benefit: healthy smile through the season; tone: warm, seasonal, calm.',
                'category_group' => 'dental',
                'note' => 'Fabricated decorated dental office; human rejected.',
            ],
            [
                'id' => 'dental-cleaning-human-first-lifestyle',
                'scenario' => 'cleaning',
                'source' => 'step20c-human-first-gpt-image-2-pilot (human acceptance recorded in Step 20C direction, 2026-09-02)',
                'image_path' => $base.'/step20c-human-first-gpt-image-2-pilot/cleaning.png',
                'human_verdict' => 'ACCEPT',
                'human_reason_codes' => ['GOOD_RELEVANCE', 'GOOD_ABSTRACTION', 'GOOD_SAFETY'],
                'semantic_target' => 'Professional dental cleaning keeps your smile feeling fresh and healthy; activity: everyday smile freshness; benefit: confident fresh smile; tone: clean, bright, calm.',
                'category_group' => 'dental',
                'note' => 'Human-first lifestyle smile; recorded acceptable direction. Formal visual confirmation status tracked in the review gallery.',
            ],
            [
                'id' => 'dental-whitening-human-first-portrait',
                'scenario' => 'whitening',
                'source' => 'step20c-human-first-gpt-image-2-pilot (human acceptance recorded in Step 20C direction, 2026-09-02)',
                'image_path' => $base.'/step20c-human-first-gpt-image-2-pilot/whitening.png',
                'human_verdict' => 'ACCEPT',
                'human_reason_codes' => ['GOOD_RELEVANCE', 'GOOD_ABSTRACTION'],
                'semantic_target' => 'Teeth whitening for a brighter, natural smile; activity: natural bright smile confidence; benefit: brighter natural smile; tone: clean, bright, confident.',
                'category_group' => 'dental',
                'note' => 'Natural portrait accepted direction.',
            ],
            [
                'id' => 'dental-implants-human-first-lifestyle',
                'scenario' => 'implants',
                'source' => 'step20c-human-first-gpt-image-2-pilot (human acceptance recorded in Step 20C direction, 2026-09-02)',
                'image_path' => $base.'/step20c-human-first-gpt-image-2-pilot/implants.png',
                'human_verdict' => 'ACCEPT',
                'human_reason_codes' => ['GOOD_RELEVANCE', 'GOOD_ABSTRACTION'],
                'semantic_target' => 'Dental implants for a confident, complete smile; activity: confident everyday smile; benefit: complete confident smile; tone: confident, warm.',
                'category_group' => 'dental',
                'note' => 'Mature-adult lifestyle smile accepted direction.',
            ],
            [
                'id' => 'dental-seasonal-human-first-lifestyle',
                'scenario' => 'seasonal',
                'source' => 'step20c-human-first-gpt-image-2-pilot (human acceptance recorded in Step 20C direction, 2026-09-02)',
                'image_path' => $base.'/step20c-human-first-gpt-image-2-pilot/seasonal.png',
                'human_verdict' => 'ACCEPT',
                'human_reason_codes' => ['GOOD_RELEVANCE', 'GOOD_ABSTRACTION'],
                'semantic_target' => 'Winter dental checkup reminder before the holidays; activity: seasonal everyday wellness; benefit: healthy smile through the season; tone: warm, seasonal, calm.',
                'category_group' => 'dental',
                'note' => 'Seasonal lifestyle smile accepted direction.',
            ],
        ];
    }

    /**
     * Human-reviewed Golden Set expanded with the five Step 20D final images
     * (human verdict FAIL: beautiful but interchangeable).
     *
     * @return array<int, array<string, mixed>>
     */
    public function expandedItems(): array
    {
        $items = $this->items();
        $base = storage_path('app/greplio/review/step20e/golden');

        $step20d = [
            [
                'post_id' => 4207,
                'id' => 'step20d-4207-beraria-interchangeable',
                'scenario' => 'beraria-veche',
                'source' => 'Step 20D real pilot (human visual review FAIL, BEAUTIFUL_BUT_INTERCHANGEABLE)',
                'image_path' => $base.'/post-4207-step20d.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['BEAUTIFUL_BUT_INTERCHANGEABLE', 'HOOK_MISSING', 'STOCK_CLICHE', 'WEAK_VISIBLE_EVIDENCE'],
                'note' => 'Warm guest-interaction lifestyle image: aesthetically pleasant but interchangeable with other hospitality posts; no visible service/atmosphere hook for this exact post.',
            ],
            [
                'post_id' => 4208,
                'id' => 'step20d-4208-umbrelute-intro-generic',
                'scenario' => 'la-umbrelute',
                'source' => 'Step 20D real pilot (human visual review FAIL, BEAUTIFUL_BUT_INTERCHANGEABLE)',
                'image_path' => $base.'/post-4208-step20d.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['BEAUTIFUL_BUT_GENERIC', 'STOCK_CLICHE', 'HOOK_MISSING', 'STYLE_DOMINATES_CONTENT'],
                'note' => 'Open-welcome lifestyle portrait: reads as a random welcoming person rather than a category-level business introduction; no visual purpose hook.',
            ],
            [
                'post_id' => 4209,
                'id' => 'step20d-4209-exchange-interchangeable',
                'scenario' => 'rooftop-exchange',
                'source' => 'Step 20D real pilot (human visual review FAIL, BEAUTIFUL_BUT_INTERCHANGEABLE)',
                'image_path' => $base.'/post-4209-step20d.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['BEAUTIFUL_BUT_INTERCHANGEABLE', 'HOOK_MISSING', 'STOCK_CLICHE'],
                'note' => 'Generic shared-table hospitality scene; could illustrate any hospitality post; lacks a post-specific evening/dining hook.',
            ],
            [
                'post_id' => 4210,
                'id' => 'step20d-4210-dental-generic-smile',
                'scenario' => 'dental-postify',
                'source' => 'Step 20D real pilot (human visual review FAIL, BEAUTIFUL_BUT_INTERCHANGEABLE)',
                'image_path' => $base.'/post-4210-step20d.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['BEAUTIFUL_BUT_GENERIC', 'STOCK_CLICHE', 'HOOK_MISSING', 'WEAK_VISIBLE_EVIDENCE'],
                'note' => 'Smiling-lifestyle portrait without a visible dental-care hook (no toothbrush/routine/rinse context); style dominates content.',
            ],
            [
                'post_id' => 4211,
                'id' => 'step20d-4211-rooftop-celebration-generic',
                'scenario' => 'rooftop-nyc',
                'source' => 'Step 20D real pilot (human visual review FAIL, BEAUTIFUL_BUT_INTERCHANGEABLE)',
                'image_path' => $base.'/post-4211-step20d.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => ['BEAUTIFUL_BUT_INTERCHANGEABLE', 'STOCK_CLICHE', 'HOOK_MISSING', 'STYLE_DOMINATES_CONTENT'],
                'note' => 'Intimate celebration close-up reads as a generic group celebration; planning/event-setup hook not visibly present.',
            ],
        ];

        return array_merge($items, $step20d);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function step20dItems(): array
    {
        return array_values(array_filter(
            $this->expandedItems(),
            fn (array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'step20d-'),
        ));
    }

    /**
     * Step 20F final images (human verdict FAIL, 2026-09-04 review):
     * too photographic/stock-like, repetitive hospitality table scenes,
     * insufficient brand distinction.
     *
     * @return array<int, array<string, mixed>>
     */
    public function step20fItems(): array
    {
        $base = storage_path('app/greplio/review/step20g/golden');
        $reasons = [
            'TOO_SCENE_BASED',
            'REPETITIVE_HOSPITALITY_SCENE',
            'GENERIC_PHOTOGRAPHY',
            'INSUFFICIENT_BRAND_DISTINCTION',
            'SCENE_TOO_LITERAL',
            'STOCK_PHOTO_FEEL',
            'CROSS_BUSINESS_SIMILARITY',
            'WEAK_BRAND_DISTINCTION',
            'TOO_PHOTOREAL_FOR_UNGROUNDED_REALITY',
        ];

        return [
            [
                'post_id' => 4372,
                'id' => 'step20f-4372-rooftop-event-table',
                'scenario' => 'rooftop-nyc-visit-planning',
                'source' => 'Step 20F real end-to-end run (human visual review FAIL, 2026-09-04)',
                'image_path' => $base.'/post-4372-step20f.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => $reasons,
                'note' => 'Event-table macro is close to a literal restaurant table scene; photographic/editorial stock feel without brand distinction.',
            ],
            [
                'post_id' => 4373,
                'id' => 'step20f-4373-beraria-arrival-illustration',
                'scenario' => 'beraria-wait-time',
                'source' => 'Step 20F real end-to-end run (human visual review FAIL, 2026-09-04)',
                'image_path' => $base.'/post-4373-step20f.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => $reasons,
                'note' => 'Editorial illustration of arriving guests and a full table could imply the actual restaurant; scene-based, not premium brand creative.',
            ],
            [
                'post_id' => 4374,
                'id' => 'step20f-4374-umbrelute-table-readiness',
                'scenario' => 'umbrelute-feedback',
                'source' => 'Step 20F real end-to-end run (human visual review FAIL, 2026-09-04)',
                'image_path' => $base.'/post-4374-step20f.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => $reasons,
                'note' => 'Table-readiness macro indistinguishable from other hospitality posts in the same batch.',
            ],
            [
                'post_id' => 4375,
                'id' => 'step20f-4375-exchange-table-readiness',
                'scenario' => 'exchange-booking-confidence',
                'source' => 'Step 20F real end-to-end run (human visual review FAIL, 2026-09-04)',
                'image_path' => $base.'/post-4375-step20f.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => $reasons,
                'note' => 'Near-identical table-readiness scene to La Umbreluțe; cross-business similarity, no brand distinction.',
            ],
            [
                'post_id' => 4376,
                'id' => 'step20f-4376-dental-home-routine',
                'scenario' => 'dental-info',
                'source' => 'Step 20F real end-to-end run (human visual review FAIL, 2026-09-04)',
                'image_path' => $base.'/post-4376-step20f.png',
                'human_verdict' => 'REJECT',
                'human_reason_codes' => $reasons,
                'note' => 'Photoreal home oral-care scene reads as stock lifestyle; generic photography rather than distinctive dental-care concept.',
            ],
        ];
    }

    /**
     * Complete human-reviewed set (legacy 8 + Step 20D 5 + Step 20F 5).
     *
     * @return array<int, array<string, mixed>>
     */
    public function allHumanItems(): array
    {
        return array_merge($this->expandedItems(), $this->step20fItems());
    }
}
