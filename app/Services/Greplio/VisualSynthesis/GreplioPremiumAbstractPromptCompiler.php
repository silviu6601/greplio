<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20G — text-free premium conceptual prompt compiler.
 *
 * Short, positive, premium-agency prompt. Visual art only: typography and
 * branding are rendered deterministically AFTER generation.
 *
 * @param  array<string, mixed>  $concept
 */
final class GreplioPremiumAbstractPromptCompiler
{
    public function compile(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioBusinessVisualDna $dna,
        array $concept,
    ): string {
        $motifs = implode(', ', array_map('strval', (array) ($concept['safe_motifs'] ?? [])));
        $materials = implode(', ', array_map('strval', (array) ($concept['safe_materials'] ?? [])));
        $actions = implode(', ', array_map('strval', (array) ($concept['safe_actions'] ?? [])));
        $palette = (string) ($concept['palette']['hint'] ?? 'warm neutral restrained palette');
        $safeArea = (string) ($concept['text_safe_area'] ?? 'BOTTOM');

        return trim(
            'Premium conceptual editorial background for a Google Business Profile post about '.$kernel->primaryIdea.'. '
            .'Composition: '.(string) ($concept['style_phrase'] ?? 'refined premium editorial composition')
            .'; abstraction level '.(string) ($concept['abstraction_level'] ?? 'MEDIUM')
            .'; visual energy '.(string) ($concept['visual_energy'] ?? 'MEDIUM').'. '
            .'Visible topic cues, abstract and refined: '.$motifs.'. Materials: '.$materials.'. Action mood: '.$actions.'. '
            .'Palette: '.$palette.'; season influence: '.$kernel->season.'. '
            .'Keep the '.$safeArea.' area calm with smooth intentional negative space where typography may be placed later. '
            .'STRICT: visual art only — absolutely no written words, letters, numbers, business names, logos, signage, watermarks or pseudo-text; '
            .'no people (people are not part of this concept); no real business premises, venue, staff, product, dish, drink, view or recognizable geography. '
            .'Premium agency-quality creative, not random abstract art: the post topic must remain readable through the motifs.'
        );
    }
}
