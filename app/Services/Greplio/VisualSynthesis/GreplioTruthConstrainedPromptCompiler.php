<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D — canonical truth-constrained prompt compiler.
 *
 * Order is fixed: DESIRED SCENE, SEMANTIC CONNECTION, VISUAL DNA,
 * COMPOSITION/LIGHT/CAMERA, ABSTRACTION REQUIREMENT, FORBIDDEN BUSINESS
 * REALITY. The positive scene carries most of the control; the forbidden
 * section is a short boundary, never a giant negative list. The business
 * name and the literal city/location are never included for ordinary posts.
 */
final class GreplioTruthConstrainedPromptCompiler
{
    public function compile(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        VisualConcept $concept,
    ): string {
        $categoryNote = $this->categorySafetyNote($kernel, $envelope);
        $anchors = implode(', ', $concept->semanticAnchors);

        $scene = trim($concept->sceneDescription);
        if ($scene !== '' && ! str_ends_with($scene, '.')) {
            $scene .= '.';
        }

        return trim(
            'TRUTH_CONSTRAINED_VISUAL_V1 — professional marketing photograph for a fictional social-media post. '
            .'A. DESIRED SCENE: '.$scene.' '
            .'B. SEMANTIC CONNECTION TO POST: This image supports a post about '.$kernel->primaryIdea
            .' by showing '.$concept->activity.'; the benefit is '.$kernel->benefit
            .' and the emotional tone is '.$kernel->emotionalTone.'. Visual anchors to carry: '.$anchors.'. '
            .'C. VISUAL DNA: '.$dna->toPromptPhrase().' '
            .'D. COMPOSITION / LIGHT / CAMERA: '.$concept->composition
            .', camera distance '.$concept->cameraDistance
            .', '.$dna->depthOfField
            .', '.$dna->lightingStyle
            .', intentional negative space, clear focal subject and a non-cluttered frame. Season mood: '.$kernel->season.'. '
            .'E. ABSTRACTION REQUIREMENT: The setting is intentionally anonymous — close or defocused framing, shallow depth of field, '
            .'unidentifiable generic architecture or neutral surfaces, no signage, no readable text, no recognizable geography or landmark, '
            .'and no scenery that could be mistaken for a real venue, street, skyline or property. '
            .$categoryNote.' '
            .'F. FORBIDDEN BUSINESS REALITY: Never depict or imply any real business, its actual premises, interior, exterior, furniture, '
            .'layout, view, staff, customers, patients, dish, drink, product, equipment, vehicle, room, listing or signage. '
            .'No business name, personal name, logo, brand mark, uniform, address, price, menu, offer, hours or readable text. '
            .'No before/after or guaranteed-result imagery. Never add '."'".'actual business'."'".' documentary claims. '
            .'The image must be photorealistic premium commercial photography with believable natural texture, credible light and '
            .'professional marketing composition; no AI gloss, plastic skin, oversaturation or busy background.'
        );
    }

    private function categorySafetyNote(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
    ): string {
        $group = strtolower($envelope->categoryGroup);
        if (in_array($group, ['bar', 'restaurant', 'hospitality'], true)) {
            $isCelebration = $kernel->direction === GreplioVisualSemanticKernelService::DIRECTION_CELEBRATION_PLANNING;

            return $isCelebration
                ? 'Any beverages shown are unbranded sparkling non-alcoholic drinks; do not create alcohol-product advertising.'
                : 'Keep the mood hospitality/social; any beverage shown is unbranded and generic and never the focus of the image.';
        }

        return '';
    }
}
