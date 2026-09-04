<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D post semantic kernel.
 *
 * The kernel is the "specific about the idea" half of the truth-constrained
 * synthesis: it records what the post means and may show, never what the
 * business actually is.
 *
 * @param  array<int, string>  $safeSubjects
 * @param  array<int, string>  $safeObjects
 * @param  array<int, string>  $semanticAnchors
 */
final class GreplioVisualSemanticKernel
{
    public function __construct(
        public readonly string $language,
        public readonly string $direction,
        public readonly string $purpose,
        public readonly string $primaryIdea,
        public readonly string $primaryActivity,
        public readonly string $benefit,
        public readonly string $emotionalTone,
        public readonly array $safeSubjects,
        public readonly array $safeObjects,
        public readonly string $season,
        public readonly string $settingClass,
        public readonly string $socialContext,
        public readonly string $visualEnergy,
        public readonly array $semanticAnchors,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'POST_LANGUAGE' => $this->language,
            'DIRECTION' => $this->direction,
            'POST_PURPOSE' => $this->purpose,
            'PRIMARY_IDEA' => $this->primaryIdea,
            'PRIMARY_ACTIVITY' => $this->primaryActivity,
            'BENEFIT' => $this->benefit,
            'EMOTIONAL_TONE' => $this->emotionalTone,
            'SAFE_SUBJECTS' => $this->safeSubjects,
            'SAFE_OBJECTS' => $this->safeObjects,
            'SEASON' => $this->season,
            'SETTING_CLASS' => $this->settingClass,
            'SOCIAL_CONTEXT' => $this->socialContext,
            'VISUAL_ENERGY' => $this->visualEnergy,
            'KEY_SEMANTIC_ANCHORS' => $this->semanticAnchors,
        ];
    }

    /**
     * Compact semantic target used by the pixel judge and the optional local
     * semantic scorer. It intentionally excludes the raw post copy so noisy
     * business text (addresses, hours, thanks, review words) cannot dilute the
     * similarity comparison.
     */
    public function semanticTargetText(): string
    {
        $anchors = implode(', ', $this->semanticAnchors);

        return trim(
            'Primary idea: '.$this->primaryIdea.'. '
            .'Activity: '.$this->primaryActivity.'. '
            .'Benefit: '.$this->benefit.'. '
            .'Tone: '.$this->emotionalTone.'. '
            .'Setting class: '.$this->settingClass.'. '
            .'Semantic anchors: '.$anchors.'.'
        );
    }
}
