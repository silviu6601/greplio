<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20E — visual concept planner.
 *
 * Produces exactly THREE textual concepts that differ in VISUAL IDEA and
 * REPRESENTATION MODE. People are never the default answer: each concept
 * carries a distinctive visual semantic hook and a one-sentence
 * UNIQUE_VISUAL_IDEA. A diversity hard gate runs before any image call.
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
     * @return array{concepts: array<int, VisualConcept>, ranked_ids: array<int, string>, rationale: string, diversity: array<string, mixed>}
     */
    public function plan(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        int $seed = 0,
        ?string $variantHint = null,
    ): array {
        $profiles = $this->profilesFor($kernel->direction);
        $mood = $this->moodForHint($variantHint);
        $concepts = [];

        foreach (array_values($profiles) as $index => $profile) {
            $concepts[] = $this->buildConcept($kernel, $envelope, $dna, $profile, $seed + $index, chr(65 + $index), $mood);
        }

        $diversity = $this->verifyDiversity($concepts);
        $ranked = $concepts;
        if ($diversity['pass']) {
            usort($ranked, fn (VisualConcept $a, VisualConcept $b): int => $b->totalScore <=> $a->totalScore);
        }
        $rankedIds = array_map(fn (VisualConcept $concept): string => $concept->id, $ranked);

        return [
            'concepts' => $concepts,
            'ranked_ids' => $rankedIds,
            'rationale' => 'Three materially different concepts (visual idea + representation mode) were planned and pre-scored. Generic people-only concepts are rejected before generation.',
            'diversity' => $diversity,
        ];
    }

    /**
     * @param  array<int, VisualConcept>  $concepts
     * @return array{pass: bool, reasons: array<int, string>, same_subject_type: bool, same_activity: bool, same_composition: bool, same_representation_mode: bool, same_semantic_hook: bool}
     */
    public function verifyDiversity(array $concepts): array
    {
        $ids = array_map(fn (VisualConcept $c): string => $c->id, $concepts);
        $subjectTypes = array_unique(array_map(fn (VisualConcept $c): string => $c->subjectType, $concepts));
        $activities = array_unique(array_map(fn (VisualConcept $c): string => mb_strtolower($c->activity), $concepts));
        $compositions = array_unique(array_map(fn (VisualConcept $c): string => mb_strtolower($c->composition), $concepts));
        $modes = array_unique(array_map(fn (VisualConcept $c): string => $c->representationMode?->value ?? 'UNSET', $concepts));
        $hooks = array_unique(array_map(fn (VisualConcept $c): string => mb_strtolower((string) $c->visualHook), $concepts));

        $sameSubject = count($subjectTypes) < 2;
        $sameActivity = count($activities) < 2;
        $sameComposition = count($compositions) < 2;
        $sameMode = count($modes) < 2;
        $sameHook = count($hooks) < 2;
        $reasons = [];
        if ($sameSubject) {
            $reasons[] = 'concepts share the same subject type';
        }
        if ($sameActivity) {
            $reasons[] = 'concepts share the same activity';
        }
        if ($sameComposition) {
            $reasons[] = 'concepts share the same composition';
        }
        if ($sameMode) {
            $reasons[] = 'concepts share the same representation mode';
        }
        if ($sameHook) {
            $reasons[] = 'concepts share the same semantic hook';
        }
        if (count($ids) !== 3) {
            $reasons[] = 'expected exactly three concepts';
        }

        return [
            'pass' => $reasons === [],
            'reasons' => $reasons,
            'same_subject_type' => $sameSubject,
            'same_activity' => $sameActivity,
            'same_composition' => $sameComposition,
            'same_representation_mode' => $sameMode,
            'same_semantic_hook' => $sameHook,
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
        string $mood,
    ): VisualConcept {
        $subject = $this->render((string) $profile['subject'], $kernel, $envelope, $mood);
        $activity = $this->render((string) $profile['activity'], $kernel, $envelope, $mood);
        $composition = $this->render((string) $profile['composition'], $kernel, $envelope, $mood);
        $setting = $this->render((string) $profile['setting'], $kernel, $envelope, $mood);
        $scene = $this->render((string) $profile['scene'], $kernel, $envelope, $mood);
        $title = $this->render((string) $profile['title'], $kernel, $envelope, $mood);
        $hook = $this->render((string) $profile['hook'], $kernel, $envelope, $mood);
        $unique = $this->render((string) $profile['unique'], $kernel, $envelope, $mood);
        $mode = VisualRepresentationMode::tryFrom((string) $profile['mode']) ?? VisualRepresentationMode::PhotorealEditorial;
        $generic = $this->isGenericConcept($subject, $activity, $hook);

        $relevance = (int) ($profile['relevance'] ?? 8);
        $compliance = (int) ($profile['compliance'] ?? 10);
        $risk = (int) ($profile['risk'] ?? 10);
        $distinctiveness = (int) ($profile['distinctiveness'] ?? 7) + (abs($seed) % 2);
        $marketing = (int) ($profile['marketing'] ?? 7);
        if (str_contains($dna->premiumVsCasual, 'premium')) {
            $marketing = min(10, $marketing + 1);
        }
        if ($generic) {
            $relevance = max(1, $relevance - 4);
            $marketing = max(1, $marketing - 3);
            $distinctiveness = max(1, $distinctiveness - 2);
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
            rationale: $this->render((string) ($profile['rationale'] ?? ''), $kernel, $envelope, $mood),
            representationMode: $mode,
            visualHook: $hook,
            uniqueVisualIdea: $unique,
            hookVisibility: (string) ($profile['hook_visibility'] ?? 'PRIMARY'),
            peoplePresent: (bool) ($profile['people'] ?? false),
            subjectType: (string) ($profile['subject_type'] ?? 'scene'),
            conceptTooGeneric: $generic,
        );
    }

    /**
     * Generic smiling-people / filler detection (interchangeability guard).
     */
    public function isGenericConcept(string $subject, string $activity, string $hook): bool
    {
        $subjectLow = mb_strtolower($subject);
        $activityLow = mb_strtolower($activity);
        $hookLow = mb_strtolower($hook);
        $smiling = preg_match('/smil(ing|es)?\b/', $subjectLow) === 1;
        $peopleOnly = preg_match('/\b(adults?|woman|women|man|men|people|friends|guests|diners|family)\b/', $subjectLow) === 1
            && ! str_contains($activityLow, 'arrang')
            && ! str_contains($activityLow, 'brush')
            && ! str_contains($activityLow, 'rinse')
            && ! str_contains($activityLow, 'set')
            && ! str_contains($activityLow, 'welcome');
        $fillerObjects = preg_match('/\b(coffee cup|stones?|plant|zen|abstract still life)\b/', $subjectLow) === 1;
        $noHook = ! app(GreplioVisualSemanticHookService::class)->isVisualHook($hook);

        return ($smiling || $peopleOnly || $fillerObjects) && $noHook;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function profilesFor(string $direction): array
    {
        return match ($direction) {
            GreplioVisualSemanticKernelService::DIRECTION_CELEBRATION_PLANNING => [
                [
                    'title' => 'celebration preparation macro',
                    'mode' => VisualRepresentationMode::MacroDetail->value,
                    'hook' => 'hands arranging event place settings and neutral occasion decor',
                    'unique' => 'hands arranging an elegant event table before guests arrive',
                    'subject' => 'hands arranging neutral event place settings, simple florals and unbranded glassware',
                    'activity' => 'arranging celebration details before guests arrive',
                    'composition' => 'tight macro composition with one clear focal action and soft bokeh',
                    'camera' => 'close',
                    'setting' => 'clean anonymous table surface, warm soft light',
                    'scene' => 'High-end close photograph of event-preparation hands arranging elegant neutral decor and place settings; softly blurred festive guests and warm evening light sit far in the background; {mood} no signage, logo or readable text anywhere.',
                    'people' => false,
                    'subject_type' => 'object-action-detail',
                    'relevance' => 10,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 9,
                    'marketing' => 9,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'visible planning action is the hook; mode macro keeps it photoreal-safe',
                ],
                [
                    'title' => 'elevated celebration editorial illustration',
                    'mode' => VisualRepresentationMode::EditorialIllustration->value,
                    'hook' => 'festive elevated celebration being prepared with tables and light',
                    'unique' => 'stylized elevated celebration prepared through festive light and movement',
                    'subject' => 'a sophisticated elevated evening celebration being prepared: tables laid, festive lighting, small elegant silhouettes at a distance',
                    'activity' => 'preparing and beginning an elegant evening celebration',
                    'composition' => 'wide premium illustration composition with anonymous architecture and clear festive focal point',
                    'camera' => 'wide',
                    'setting' => 'anonymous elevated interior with defocused architecture, no recognizable place',
                    'scene' => 'Premium contemporary editorial illustration of a sophisticated elevated urban celebration being prepared for guests: festive lighting, laid tables and social energy; anonymous architecture, no recognizable skyline, signage, logo or identifiable venue.',
                    'people' => true,
                    'subject_type' => 'illustrated-scene',
                    'relevance' => 9,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 9,
                    'marketing' => 8,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'illustration carries the wide scene safely',
                ],
                [
                    'title' => 'occasion moment photoreal',
                    'mode' => VisualRepresentationMode::PhotorealEditorial->value,
                    'hook' => 'small celebration moment with visible occasion cues at a decorated table',
                    'unique' => 'small group celebrating at a decorated anonymous table with occasion cues',
                    'subject' => 'a small group of fictional adults sharing an explicit celebration moment at a table decorated with candles and florals',
                    'activity' => 'toasting and celebrating a specific occasion together',
                    'composition' => 'close-medium candid framing with occasion decor clearly visible in the foreground',
                    'camera' => 'close-medium',
                    'setting' => 'anonymous warm space, no venue identity',
                    'scene' => 'Photoreal close scene of a small group celebrating at a table visibly set for an occasion — candles, florals and decorated place settings; the celebration itself is the hook, not just drinks or smiling; {mood} no signage or readable text.',
                    'people' => true,
                    'subject_type' => 'social-occasion',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 8,
                    'hook_visibility' => 'SECONDARY',
                    'rationale' => 'people-led option kept as third concept; occasion decor keeps it from being a generic toast',
                ],
            ],
            GreplioVisualSemanticKernelService::DIRECTION_HOSPITALITY_SOCIAL,
            GreplioVisualSemanticKernelService::DIRECTION_DINING_SOCIAL => [
                [
                    'title' => 'hospitality table-readiness macro',
                    'mode' => VisualRepresentationMode::MacroDetail->value,
                    'hook' => 'table readiness: a place setting being finished with care',
                    'unique' => 'a table readiness detail conveying attentive hospitality before guests sit',
                    'subject' => 'hands finishing an elegant neutral place setting: folded napkin, simple glass, warm candlelight',
                    'activity' => 'setting and preparing a table with attentive care',
                    'composition' => 'tight macro composition with clean focus and generous negative space',
                    'camera' => 'close',
                    'setting' => 'anonymous warm table surface, no venue identity',
                    'scene' => 'Close photoreal detail of a prepared table: folded napkin, unbranded glass and warm candlelight; the visible action is hospitality preparation, not people posing; {mood} no staff, uniform, menu, signage or readable text.',
                    'people' => false,
                    'subject_type' => 'object-action-detail',
                    'relevance' => 10,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 9,
                    'marketing' => 9,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'prepared-experience hook is post-specific and safe in macro',
                ],
                [
                    'title' => 'welcome arrival editorial illustration',
                    'mode' => VisualRepresentationMode::EditorialIllustration->value,
                    'hook' => 'guests arriving to a prepared table in an anonymous warm space',
                    'unique' => 'welcoming arrival at a prepared evening table in an anonymous space',
                    'subject' => 'fictional guests arriving to a prepared, warmly lit table in an anonymous interior',
                    'activity' => 'a welcoming arrival and seating moment',
                    'composition' => 'wide premium editorial illustration with the prepared table as the focal point',
                    'camera' => 'medium-wide',
                    'setting' => 'stylized anonymous interior, no readable or recognizable place',
                    'scene' => 'Premium editorial illustration of a warm evening hospitality moment: guests arriving to a prepared table, a subtle welcome gesture, warm interior light, anonymous space; no staff uniforms, signage, logo or identifiable venue.',
                    'people' => true,
                    'subject_type' => 'illustrated-scene',
                    'relevance' => 9,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 8,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'illustration carries the arrival hook without implying a real venue',
                ],
                [
                    'title' => 'shared table photoreal detail',
                    'mode' => VisualRepresentationMode::PhotorealEditorial->value,
                    'hook' => 'shared unbranded table moment with visible food/table context',
                    'unique' => 'shared unbranded evening table moment with visible food context',
                    'subject' => 'fictional adults at an anonymous table sharing simple unbranded food and conversation',
                    'activity' => 'sharing an everyday meal together at a prepared table',
                    'composition' => 'close-medium candid framing where the food/tableware stays clearly visible',
                    'camera' => 'close-medium',
                    'setting' => 'anonymous warm room, defocused background',
                    'scene' => 'Photoreal close scene of a shared evening table with simple unbranded shared plates clearly in frame; interaction is secondary to the shared-meal context; {mood} no restaurant identity, menu, staff or signage.',
                    'people' => true,
                    'subject_type' => 'shared-meal',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 8,
                    'hook_visibility' => 'SECONDARY',
                    'rationale' => 'photoreal people option only valid with visible meal context',
                ],
            ],
            GreplioVisualSemanticKernelService::DIRECTION_WELCOME_INTRO => [
                [
                    'title' => 'inviting place editorial illustration',
                    'mode' => VisualRepresentationMode::EditorialIllustration->value,
                    'hook' => 'an open, inviting category-level space with warm light and a ready table',
                    'unique' => 'an inviting interior scene with warm light and an open table welcoming a first visit',
                    'subject' => 'an elegant open lounge-like interior with warm evening light and a prepared table, no people needed',
                    'activity' => 'presenting an open, inviting first-visit atmosphere',
                    'composition' => 'medium editorial illustration focused on the inviting space and table',
                    'camera' => 'medium',
                    'setting' => 'stylized anonymous interior communicating bar/lounge/eatery purpose without identity',
                    'scene' => 'Premium editorial illustration of an inviting open space: warm light, an open table, soft lounge-like atmosphere that clearly reads as a place to gather — with no storefront, sign, logo, readable text or identifiable venue.',
                    'people' => false,
                    'subject_type' => 'illustrated-scene',
                    'relevance' => 10,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 9,
                    'marketing' => 8,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'category-level purpose is the hook; illustration avoids fake venue photos',
                ],
                [
                    'title' => 'welcome detail macro',
                    'mode' => VisualRepresentationMode::MacroDetail->value,
                    'hook' => 'an inviting welcome detail: open warm light and a simple prepared surface',
                    'unique' => 'warm open light on a simple welcome detail with no identity',
                    'subject' => 'an inviting welcome detail — warm light spilling onto a simple neutral table with an unbranded glass and folded napkin',
                    'activity' => 'a first-visit welcome expressed through light and a prepared surface',
                    'composition' => 'minimal macro composition with generous negative space',
                    'camera' => 'close',
                    'setting' => 'neutral surface in warm open light, no place identity',
                    'scene' => 'Photoreal macro of warm open light on a simple prepared welcome detail (glass, folded napkin); the open light and readiness communicate invitation without any person, sign or venue.',
                    'people' => false,
                    'subject_type' => 'object-action-detail',
                    'relevance' => 9,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 7,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'object-led welcome is safe and not a random portrait',
                ],
                [
                    'title' => 'open welcome photoreal',
                    'mode' => VisualRepresentationMode::PhotorealEditorial->value,
                    'hook' => 'a guest being welcomed into an open, warm anonymous space',
                    'unique' => 'a first-visit welcome moment in an open anonymous space',
                    'subject' => 'a fictional guest stepping into an open, warmly lit anonymous space where a table is ready',
                    'activity' => 'arriving and being welcomed for a first visit',
                    'composition' => 'close-medium editorial framing from inside the space toward the guest',
                    'camera' => 'close-medium',
                    'setting' => 'bright anonymous interior detail, no signage or venue identity',
                    'scene' => 'Photoreal close scene of a guest arriving into an open warm space with a prepared table; the welcome/arrival action is visible and no staff, uniform, sign or venue identity appears.',
                    'people' => true,
                    'subject_type' => 'arrival-moment',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 8,
                    'hook_visibility' => 'SECONDARY',
                    'rationale' => 'people-led arrival option kept only with an open-space hook',
                ],
            ],
            GreplioVisualSemanticKernelService::DIRECTION_ORAL_WELLNESS => [
                [
                    'title' => 'morning oral-care routine',
                    'mode' => VisualRepresentationMode::PhotorealEditorial->value,
                    'hook' => 'morning brushing routine with a toothbrush and water',
                    'unique' => 'morning oral-care routine with a toothbrush and water in clean home light',
                    'subject' => 'a fictional adult brushing their teeth at a clean home sink in soft morning light, then a natural smile',
                    'activity' => 'an everyday morning oral-care routine',
                    'composition' => 'clean editorial framing with the toothbrush and sink visible and the person naturally smiling after care',
                    'camera' => 'close-medium',
                    'setting' => 'bright clean home bathroom corner, no clinic cues',
                    'scene' => 'Photoreal morning routine: toothbrush and water clearly visible at a clean home sink, a naturally smiling adult after brushing; early-autumn morning light; no clinic, staff, equipment, gown or before/after imagery.',
                    'people' => true,
                    'subject_type' => 'oral-care-ritual',
                    'relevance' => 10,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 9,
                    'marketing' => 9,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'the routine is visibly dental; smile is a result, not the whole idea',
                ],
                [
                    'title' => 'dental-care macro objects',
                    'mode' => VisualRepresentationMode::MacroDetail->value,
                    'hook' => 'toothbrush, water and a seasonal morning cue',
                    'unique' => 'oral-care objects with a seasonal morning cue in a clean home setting',
                    'subject' => 'a clean toothbrush beside a glass of water on a bright neutral sink with subtle seasonal morning light',
                    'activity' => 'a calm fresh-morning oral-care detail',
                    'composition' => 'tight macro composition with one clear focal object',
                    'camera' => 'close',
                    'setting' => 'bright neutral home surface, no clinic',
                    'scene' => 'Photoreal macro of everyday oral-care objects — toothbrush and water — in soft early-autumn morning light on a clean neutral surface; visibly about dental care, not decoration.',
                    'people' => false,
                    'subject_type' => 'object-action-detail',
                    'relevance' => 9,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 7,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'object-led care hook is clearly dental',
                ],
                [
                    'title' => 'care routine editorial illustration',
                    'mode' => VisualRepresentationMode::EditorialIllustration->value,
                    'hook' => 'stylized everyday care ritual with water and morning light',
                    'unique' => 'stylized everyday oral-care ritual in clean morning light',
                    'subject' => 'a refined editorial illustration of an everyday oral-care ritual: toothbrush, water, soft morning light',
                    'activity' => 'a calm care ritual visualized as a premium still-life scene',
                    'composition' => 'clean premium illustration composition with a single care focal point',
                    'camera' => 'medium',
                    'setting' => 'stylized bright home atmosphere, no clinical cues',
                    'scene' => 'Premium editorial illustration of an everyday oral-care ritual: a toothbrush and glass of water in clean morning light, calm home atmosphere; clearly dental, clearly not a clinic.',
                    'people' => false,
                    'subject_type' => 'illustrated-scene',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 8,
                    'hook_visibility' => 'SECONDARY',
                    'rationale' => 'illustration variant for freshness',
                ],
            ],
            GreplioVisualSemanticKernelService::DIRECTION_LOCAL_COMMUNITY => [
                [
                    'title' => 'neighborhood greeting photoreal',
                    'mode' => VisualRepresentationMode::PhotorealEditorial->value,
                    'hook' => 'everyday neighbors greeting each other in seasonal light',
                    'unique' => 'everyday people sharing a seasonal neighborhood greeting',
                    'subject' => 'fictional everyday people exchanging a warm greeting on an anonymous seasonal street-adjacent setting',
                    'activity' => 'a friendly everyday neighborhood greeting',
                    'composition' => 'close-medium candid framing, background anonymous and defocused',
                    'camera' => 'close-medium',
                    'setting' => 'generic seasonal outdoor mood, no street signs or landmarks',
                    'scene' => 'Photoreal everyday moment of neighbors greeting each other in seasonal light; background is anonymous; no signs, streets, buildings or geography that can be identified.',
                    'people' => true,
                    'subject_type' => 'community-moment',
                    'relevance' => 9,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 8,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'greeting action is the hook',
                ],
                [
                    'title' => 'community seasonal illustration',
                    'mode' => VisualRepresentationMode::EditorialIllustration->value,
                    'hook' => 'a stylized seasonal community moment with everyday activity',
                    'unique' => 'stylized seasonal community life with everyday activity',
                    'subject' => 'premium illustration of everyday community life in seasonal light, small anonymous figures engaged in ordinary activity',
                    'activity' => 'everyday seasonal community life',
                    'composition' => 'wide premium illustration with an anonymous neighborhood-feeling space',
                    'camera' => 'wide',
                    'setting' => 'stylized anonymous seasonal space',
                    'scene' => 'Premium editorial illustration of seasonal community life: everyday activity, warm light, anonymous space; no readable signs or recognizable places.',
                    'people' => true,
                    'subject_type' => 'illustrated-scene',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 7,
                    'hook_visibility' => 'SECONDARY',
                    'rationale' => 'wide community atmosphere variant',
                ],
                [
                    'title' => 'seasonal object macro',
                    'mode' => VisualRepresentationMode::MacroDetail->value,
                    'hook' => 'seasonal everyday object detail in community light',
                    'unique' => 'a seasonal everyday object detail in soft community light',
                    'subject' => 'simple seasonal everyday objects arranged with meaning',
                    'activity' => 'a calm seasonal everyday moment',
                    'composition' => 'minimal macro composition',
                    'camera' => 'close',
                    'setting' => 'neutral seasonal surface, no place identity',
                    'scene' => 'Photoreal macro of simple seasonal everyday objects; relevant only when the objects clearly relate to the community/season topic — never decorative stones or plants as filler.',
                    'people' => false,
                    'subject_type' => 'object-action-detail',
                    'relevance' => 7,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 6,
                    'hook_visibility' => 'SECONDARY',
                    'rationale' => 'object variant ranked lower; filler risk flagged',
                ],
            ],
            default => [
                [
                    'title' => 'benefit action photoreal',
                    'mode' => VisualRepresentationMode::PhotorealEditorial->value,
                    'hook' => 'a concrete everyday action that stands for the service benefit',
                    'unique' => 'a concrete everyday action that visually represents the post benefit',
                    'subject' => 'an anonymous everyday scene where one clear action communicates the benefit',
                    'activity' => 'performing the benefit-related everyday action',
                    'composition' => 'clean editorial framing with one focal action',
                    'camera' => 'close-medium',
                    'setting' => 'anonymous neutral lifestyle space',
                    'scene' => 'Photoreal scene of one clear benefit-related everyday action with no business identity, signage or readable text.',
                    'people' => false,
                    'subject_type' => 'object-action-detail',
                    'relevance' => 8,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 8,
                    'hook_visibility' => 'PRIMARY',
                    'rationale' => 'action-led default, not people-led',
                ],
                [
                    'title' => 'benefit editorial illustration',
                    'mode' => VisualRepresentationMode::EditorialIllustration->value,
                    'hook' => 'the benefit as a refined conceptual illustration',
                    'unique' => 'the post benefit expressed as a refined premium illustration',
                    'subject' => 'a premium editorial illustration expressing the benefit through one clear everyday metaphor',
                    'activity' => 'illustrating the benefit concept',
                    'composition' => 'clean premium illustration composition',
                    'camera' => 'medium',
                    'setting' => 'stylized neutral space',
                    'scene' => 'Premium editorial illustration of the post benefit with one clear everyday metaphor; no text, logo, sign or business identity.',
                    'people' => false,
                    'subject_type' => 'illustrated-scene',
                    'relevance' => 7,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 8,
                    'marketing' => 7,
                    'hook_visibility' => 'SECONDARY',
                    'rationale' => 'illustrated variant',
                ],
                [
                    'title' => 'benefit macro detail',
                    'mode' => VisualRepresentationMode::MacroDetail->value,
                    'hook' => 'an everyday object detail tied to the benefit',
                    'unique' => 'an everyday object detail that directly stands for the benefit',
                    'subject' => 'a close detail of the everyday object that stands for the benefit',
                    'activity' => 'a close benefit-related detail',
                    'composition' => 'macro composition with one clear focal object',
                    'camera' => 'close',
                    'setting' => 'neutral clean surface',
                    'scene' => 'Photoreal macro of an everyday object directly tied to the benefit; filler objects (stones, plants, coffee cups) are rejected when not tied to the post.',
                    'people' => false,
                    'subject_type' => 'object-action-detail',
                    'relevance' => 7,
                    'compliance' => 10,
                    'risk' => 10,
                    'distinctiveness' => 7,
                    'marketing' => 6,
                    'hook_visibility' => 'SECONDARY',
                    'rationale' => 'object variant ranked lower',
                ],
            ],
        };
    }

    private function moodForHint(?string $variantHint): string
    {
        return match ($variantHint) {
            'city_evening' => 'Soft blurred city-evening light beyond an anonymous window (never a recognizable skyline).',
            'intimate_service' => 'Warm intimate candlelight with no identifying venue.',
            default => '',
        };
    }

    /**
     * @param  array<int, string>  $profile
     * @return array<int, string>
     */
    private function anchorsFor(GreplioVisualSemanticKernel $kernel, array $profile): array
    {
        $overrides = array_values(array_map('strval', (array) ($profile['anchors'] ?? [])));
        $anchors = $overrides !== [] ? $overrides : $kernel->semanticAnchors;

        return array_values(array_unique(array_slice($anchors, 0, 4)));
    }

    private function render(
        string $template,
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        string $mood,
    ): string {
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
            '{mood}' => $mood,
        ];

        return trim(strtr($template, $placeholders));
    }
}
