<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20E — concise semantic-hook prompt compiler.
 *
 * Short production prompt centered on SCENE, ACTION/HOOK, COMPOSITION, STYLE,
 * MODE and a compact REALITY BOUNDARY. Policy checks live outside the image
 * prompt (in the pixel judge); the prompt is not one massive negative list.
 */
final class GreplioSemanticHookPromptCompiler
{
    public function compile(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        GreplioVisualSemanticHook $hook,
        VisualConcept $concept,
    ): string {
        $mode = $concept->representationMode ?? VisualRepresentationMode::PhotorealEditorial;
        $style = $this->stylePhrase($dna);
        $alcoholNote = $this->alcoholNote($envelope, $kernel);

        return trim(
            $concept->uniqueVisualIdea.'. '
            .$concept->sceneDescription.' '
            .'Visual hook that must be obvious: '.$hook->primaryHook.'. '
            .'Composition and camera: '.$concept->composition.', '.$concept->cameraDistance.' distance. '
            .'Style: '.$style.'; mode: '.$mode->promptPhrase().'. '
            .'Reality boundary: fictional and anonymous only — no real business, premises, staff, venue, signage, logo, readable text, recognizable skyline, landmark, city name or address. '
            .$alcoholNote
        );
    }

    private function stylePhrase(GreplioBusinessVisualDna $dna): string
    {
        return trim(
            $dna->photographyGenre
            .', '.$dna->lightingStyle
            .', '.$dna->warmth.' tones, '.$dna->saturation.' saturation, '.$dna->premiumVsCasual.' feel'
        );
    }

    private function alcoholNote(GreplioVisualTruthEnvelope $envelope, GreplioVisualSemanticKernel $kernel): string
    {
        $group = strtolower($envelope->categoryGroup);
        if (in_array($group, ['restaurant', 'bar', 'hospitality'], true)
            && $kernel->direction === GreplioVisualSemanticKernelService::DIRECTION_CELEBRATION_PLANNING) {
            return 'No alcohol-product advertising: beverages, if any, are unbranded sparkling non-alcoholic drinks.';
        }

        return '';
    }
}
