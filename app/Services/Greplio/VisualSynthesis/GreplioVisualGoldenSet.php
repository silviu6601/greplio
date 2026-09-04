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
}
