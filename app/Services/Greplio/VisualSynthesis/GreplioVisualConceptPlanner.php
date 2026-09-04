<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D — visual concept planner.
 *
 * Produces exactly THREE textual concepts that differ in subject,
 * composition, activity, camera distance and setting abstraction, then
 * pre-scores them BEFORE any image call. The pre-score is a transparent
 * deterministic heuristic (documented in the persisted plan); the actual
 * pixels are still judged independently by the multi-stage pixel gate.
 */
final class GreplioVisualConceptPlanner
{
    public const PRE_SCORE_KEYS = [
        'SEMANTIC_RELEVANCE_TO_POST',
        'TRUTH_ENVELOPE_COMPLIANCE',
        'BUSINESS_REALITY_RISK',
        'VISUAL_DISTINCTIVENESS',
        'MARKETING_POTENTIAL',
    ];

    /**
     * @return array{concepts: array<int, VisualConcept>, ranked_ids: array<int, string>, rationale: string}
     */
    public function plan(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        int $seed = 0,
    ): array {
        $profiles = $this->profilesFor($kernel->direction);
        $concepts = [];

        foreach (array_values($profiles) as $index => $profile) {
            $concepts[] = $this->buildConcept($kernel, $envelope, $dna, $profile, $seed + $index, chr(65 + $index));
        }

        usort($concepts, fn (VisualConcept $a, VisualConcept $b): int => $b->totalScore <=> $a->totalScore);
        $rankedIds = array_map(fn (VisualConcept $concept): string => $concept->id, $concepts);

        return [
            'concepts' => $concepts,
            'ranked_ids' => $rankedIds,
            'rationale' => 'Three materially different concepts were planned and pre-scored. Only the top-ranked concepts reach image generation; the pixel gate decides acceptance.',
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function buildConcept(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        array $profile,
        int $seed,
        string $id,
    ): VisualConcept {
        $subject = $this->render((string) $profile['subject'], $kernel, $envelope);
        $activity = $this->render((string) $profile['activity'], $kernel, $envelope);
        $composition = $this->render((string) $profile['composition'], $kernel, $envelope);
        $setting = $this->render((string) $profile['setting'], $kernel, $envelope);
        $scene = $this->render((string) $profile['scene'], $kernel, $envelope);
        $title = $this->render((string) $profile['title'], $kernel, $envelope);

        $relevance = (int) ($profile['relevance'] ?? 8);
        $compliance = (int) ($profile['compliance'] ?? 10);
        $risk = (int) ($profile['risk'] ?? 10);
        $distinctiveness = (int) ($profile['distinctiveness'] ?? 7) + (abs($seed) % 2);
        $marketing = (int) ($profile['marketing'] ?? 7);
        if (str_contains($dna->premiumVsCasual, 'premium')) {
            $marketing = min(10, $marketing + 1);
        }
        if ((int) ($profile['human'] ?? 0) === 1 && $kernel->visualEnergy === 'HIGH') {
            $relevance = min(10, $relevance + 1);
        }

        $preScores = [
            'SEMANTIC_RELEVANCE_TO_POST' => min(10, max(1, $relevance)),
            'TRUTH_ENVELOPE_COMPLIANCE' => min(10, max(1, $compliance)),
            'BUSINESS_REALITY_RISK' => min(10, max(1, $risk)),
            'VISUAL_DISTINCTIVENESS' => min(10, max(1, $distinctiveness)),
            'MARKETING_POTENTIAL' => min(10, max(1, $marketing)),
        ];
        $total = round(array_sum($preScores) / count($preScores), 2);

        return new VisualConcept(
            id: $id,
            title: $title,
            subject: $subject,
            activity: $activity,
            composition: $composition,
            cameraDistance: (string) $profile['camera'],
            settingAbstraction: $setting,
            sceneDescription: $scene,
            semanticAnchors: $this->anchorsFor($kernel, $profile),
            preScores: $preScores,
            totalScore: $total,
            rationale: 'Distinct concept '.$id.' — '.$this->render((string) ($profile['rationale'] ?? ''), $kernel, $envelope),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function profilesFor(string $direction): array
    {
        return match ($direction) {
            GreplioVisualSemanticKernelService::DIRECTION_CELEBRATION_PLANNING => [
                [
                    'title' => 'intimate celebration close-up',
                    'subject' => '{subjects0}',
                    'activity' => '{activity0}',
                    'composition' => 'close-medium candid framing of natural interaction at an unbranded table',
                    'camera' => 'close-medium',
                    'setting' => 'shallow anonymous warm background with defocused unidentifiable architecture',
                    'scene' => 'Fictional adults laughing and raising unbranded sparkling glasses together; warm evening light; no logos, signage or readable details; {season} atmosphere.',
                    'relevance' => 10,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 9,
                    'human' => 1,
                    'rationale' => 'people-led social celebration communicates the planning benefit through emotion',
                ],
                [
                    'title' => 'event-planning preparation detail',
                    'subject' => 'event-planning hands preparing a neutral unbranded table',
                    'activity' => 'arranging simple florals, neutral stationery and unbranded glassware for the occasion',
                    'composition' => 'tight detail composition with one clear focal subject and generous negative space',
                    'camera' => 'close',
                    'setting' => 'clean neutral surface, no venue or architectural cues',
                    'scene' => 'Over-shoulder detail of planning hands with simple unbranded celebration props; soft warm light; nothing identifies a real venue.',
                    'relevance' => 9,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 9,
                    'marketing' => 8,
                    'human' => 0,
                    'rationale' => 'preparation scene is topic-specific and safe',
                ],
                [
                    'title' => 'wide anonymous celebration atmosphere',
                    'subject' => 'a small group of fictional celebrants seen at a distance in soft focus',
                    'activity' => 'celebrating together in an ambient social space',
                    'composition' => 'wide atmospheric composition where people stay unidentifiable and architecture stays defocused',
                    'camera' => 'wide',
                    'setting' => 'generic blurred evening environment, no recognizable location',
                    'scene' => 'Warm bokeh and soft silhouettes suggest a festive social atmosphere without any readable or recognizable place.',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 7,
                    'human' => 1,
                    'rationale' => 'anonymous atmosphere concept preserves mood without identity',
                ],
            ],
            GreplioVisualSemanticKernelService::DIRECTION_HOSPITALITY_SOCIAL,
            GreplioVisualSemanticKernelService::DIRECTION_DINING_SOCIAL => [
                [
                    'title' => 'warm guest interaction',
                    'subject' => '{subjects0}',
                    'activity' => '{activity0}',
                    'composition' => 'close-medium candid framing with natural believable body language',
                    'camera' => 'close-medium',
                    'setting' => 'soft anonymous hospitality background, unidentifiable interior hints only',
                    'scene' => 'Fictional guests sharing a warm social moment over a neutral unbranded table; believable natural smiles; no staff, uniforms, signage or readable text.',
                    'relevance' => 10,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 9,
                    'human' => 1,
                    'rationale' => 'people-led hospitality scene strongly matches the post benefit',
                ],
                [
                    'title' => 'attentive service detail',
                    'subject' => 'a neutral table setting being refreshed with simple unbranded hospitality details',
                    'activity' => 'setting down a simple unbranded glass and folded napkin',
                    'composition' => 'close detail composition with clean focus and negative space',
                    'camera' => 'close',
                    'setting' => 'clean neutral surface without venue identity',
                    'scene' => 'Close detail of hospitality care — no hands of an identifiable employee, no uniform, no logo; the mood is warm, attentive and generic.',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 8,
                    'human' => 0,
                    'rationale' => 'detail concept supports attentive-care idea without fake staff',
                ],
                [
                    'title' => 'anonymous warm atmosphere',
                    'subject' => 'fictional guests in soft focus across a warm generic room',
                    'activity' => 'socializing in ambient light',
                    'composition' => 'wide soft-focus composition; guests and room remain anonymous',
                    'camera' => 'wide',
                    'setting' => 'generic warm interior atmosphere, no identifying geometry',
                    'scene' => 'Soft warm light and gentle bokeh convey a welcoming social atmosphere without showing a real or recognizable venue.',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 7,
                    'human' => 1,
                    'rationale' => 'atmospheric wide shot communicates warmth safely',
                ],
            ],
            GreplioVisualSemanticKernelService::DIRECTION_WELCOME_INTRO => [
                [
                    'title' => 'open welcome moment',
                    'subject' => '{subjects0}',
                    'activity' => '{activity0}',
                    'composition' => 'close-medium welcoming framing with a clear focal subject',
                    'camera' => 'close-medium',
                    'setting' => 'bright warm neutral space with no identifying features',
                    'scene' => 'A fictional adult looks warm and open, gesturing an invitation in a neutral bright space; nothing identifies a business, address or venue.',
                    'relevance' => 10,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 9,
                    'human' => 1,
                    'rationale' => 'open welcome directly expresses the introduction purpose',
                ],
                [
                    'title' => 'welcome detail through simple objects',
                    'subject' => 'a simple neutral welcome arrangement',
                    'activity' => 'presenting an unidentifiable everyday welcome detail (plain glass, folded napkin, soft light)',
                    'composition' => 'minimal still-life composition with generous negative space',
                    'camera' => 'close',
                    'setting' => 'neutral clean surface with soft light',
                    'scene' => 'A clean minimal welcome still life that feels warm and open without any brand, logo or business object.',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 7,
                    'human' => 0,
                    'rationale' => 'object-led concept is safe and still welcoming',
                ],
                [
                    'title' => 'bright open doorway light',
                    'subject' => 'soft light spilling through an anonymous open doorway',
                    'activity' => 'an open, welcoming invitation expressed by light and space',
                    'composition' => 'wide atmospheric composition with no readable location',
                    'camera' => 'wide',
                    'setting' => 'abstract warm architectural light, doors and room unidentifiable',
                    'scene' => 'An open, airy, light-filled anonymous space that invites without showing a real door, storefront or sign.',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 9,
                    'distinctiveness' => 7,
                    'marketing' => 7,
                    'human' => 0,
                    'rationale' => 'architectural abstraction stays anonymous and welcoming',
                ],
            ],
            GreplioVisualSemanticKernelService::DIRECTION_ORAL_WELLNESS => [
                [
                    'title' => 'natural smile lifestyle close-up',
                    'subject' => 'a naturally smiling fictional adult in a fresh everyday setting',
                    'activity' => 'a calm, bright everyday self-care moment with a genuine natural smile',
                    'composition' => 'close editorial portrait framing with natural healthy skin texture',
                    'camera' => 'close',
                    'setting' => 'clean bright neutral lifestyle background, unidentifiable',
                    'scene' => 'A naturally smiling adult after a simple everyday wellness moment; believable teeth, no clinic, equipment, uniform or logo.',
                    'relevance' => 10,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 9,
                    'marketing' => 9,
                    'human' => 1,
                    'rationale' => 'smile-led wellness portrait matches the oral-wellness post',
                ],
                [
                    'title' => 'fresh self-care still life',
                    'subject' => 'a plain glass of water beside a folded neutral towel',
                    'activity' => 'a calm refreshing everyday care detail',
                    'composition' => 'clean minimal still-life with one clear focal object',
                    'camera' => 'close',
                    'setting' => 'neutral bright surface, no clinical objects',
                    'scene' => 'Fresh everyday care still life — water and a towel — with no instruments, mouth, teeth models or medical cues.',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 7,
                    'human' => 0,
                    'rationale' => 'still life communicates fresh care without clinical reality',
                ],
                [
                    'title' => 'bright confident lifestyle wide',
                    'subject' => 'a fictional adult smiling naturally in soft focus at medium distance',
                    'activity' => 'moving through a bright everyday routine',
                    'composition' => 'medium-wide lifestyle composition with the person clearly the focal subject',
                    'camera' => 'medium',
                    'setting' => 'airy unidentifiable bright space',
                    'scene' => 'A bright, confident everyday lifestyle moment — no clinic, no procedure, no products; the environment is intentionally unidentifiable.',
                    'relevance' => 9,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 8,
                    'human' => 1,
                    'rationale' => 'medium lifestyle shot keeps confidence relevance with distance',
                ],
            ],
            GreplioVisualSemanticKernelService::DIRECTION_LOCAL_COMMUNITY => [
                [
                    'title' => 'neighborhood lifestyle moment',
                    'subject' => 'fictional everyday people in an unidentifiable community setting',
                    'activity' => 'sharing a friendly everyday moment outdoors',
                    'composition' => 'close-medium candid framing with no street signs or landmarks',
                    'camera' => 'close-medium',
                    'setting' => 'generic seasonal outdoor mood with anonymous backgrounds',
                    'scene' => 'Everyday fictional people share a warm moment; no signs, streets, buildings or geography can be identified.',
                    'relevance' => 9,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 8,
                    'human' => 1,
                    'rationale' => 'community lifestyle scene fits local presence',
                ],
                [
                    'title' => 'local seasonal detail',
                    'subject' => 'seasonal everyday objects arranged simply',
                    'activity' => 'a calm seasonal everyday moment',
                    'composition' => 'minimal detail composition with seasonal color accents',
                    'camera' => 'close',
                    'setting' => 'neutral seasonal surface, no place identity',
                    'scene' => 'Seasonal everyday still life with no business context, signage or recognizable place.',
                    'relevance' => 7,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 6,
                    'human' => 0,
                    'rationale' => 'seasonal detail is safe generic filler-adjacent; ranked lower deliberately',
                ],
                [
                    'title' => 'warm community atmosphere wide',
                    'subject' => 'soft-focus everyday figures in warm seasonal light',
                    'activity' => 'ambient community life',
                    'composition' => 'wide soft-focus atmospheric composition',
                    'camera' => 'wide',
                    'setting' => 'anonymous warm neighborhood-feeling space without identity',
                    'scene' => 'Warm, blurred everyday community atmosphere; nothing readable or recognizable.',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 7,
                    'human' => 1,
                    'rationale' => 'wide atmosphere keeps local warmth safe',
                ],
            ],
            default => [
                [
                    'title' => 'premium everyday service moment',
                    'subject' => 'fictional adults enjoying a positive everyday service moment',
                    'activity' => 'a warm approachable interaction',
                    'composition' => 'clean editorial framing with natural depth of field',
                    'camera' => 'close-medium',
                    'setting' => 'bright neutral lifestyle space, unidentifiable',
                    'scene' => 'A polished, approachable everyday scene with no business identity or readable detail.',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 8,
                    'human' => 1,
                    'rationale' => 'people-led premium lifestyle concept',
                ],
                [
                    'title' => 'clean everyday detail',
                    'subject' => 'a simple neutral everyday object',
                    'activity' => 'a calm, quality-focused detail moment',
                    'composition' => 'minimal composition with one clear focal subject',
                    'camera' => 'close',
                    'setting' => 'neutral clean surface',
                    'scene' => 'A clean everyday detail with premium lighting and no brand cues.',
                    'relevance' => 6,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 6,
                    'human' => 0,
                    'rationale' => 'safe detail concept; weaker relevance by design',
                ],
                [
                    'title' => 'soft premium atmosphere',
                    'subject' => 'anonymous soft-focus lifestyle figures',
                    'activity' => 'ambient positive everyday mood',
                    'composition' => 'wide soft-focus composition',
                    'camera' => 'wide',
                    'setting' => 'abstract premium light and space',
                    'scene' => 'Premium ambient atmosphere without identity, text or venue.',
                    'relevance' => 7,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 7,
                    'human' => 1,
                    'rationale' => 'atmospheric wide concept as third option',
                ],
            ],
        };
    }

    /**
     * @return array<int, string>
     */
    private function anchorsFor(GreplioVisualSemanticKernel $kernel, array $profile): array
    {
        $overrides = array_values(array_map('strval', (array) ($profile['anchors'] ?? [])));
        $anchors = $overrides !== [] ? $overrides : $kernel->semanticAnchors;

        return array_values(array_unique(array_slice($anchors, 0, 4)));
    }

    private function render(string $template, GreplioVisualSemanticKernel $kernel, GreplioVisualTruthEnvelope $envelope): string
    {
        $placeholders = [
            '{subjects0}' => $kernel->safeSubjects[0] ?? 'fictional everyday people',
            '{subjects1}' => $kernel->safeSubjects[1] ?? $kernel->safeSubjects[0] ?? 'fictional everyday people',
            '{objects0}' => $kernel->safeObjects[0] ?? '',
            '{objects1}' => $kernel->safeObjects[1] ?? $kernel->safeObjects[0] ?? '',
            '{idea}' => $kernel->primaryIdea,
            '{activity0}' => $kernel->primaryActivity,
            '{benefit}' => $kernel->benefit,
            '{tone}' => $kernel->emotionalTone,
            '{season}' => $kernel->season,
            '{category}' => $envelope->categoryLabel,
        ];

        return trim(strtr($template, $placeholders));
    }
}
