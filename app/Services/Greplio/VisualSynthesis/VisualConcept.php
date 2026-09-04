<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * One textual visual concept produced before any image call.
 *
 * @param  array<int, string>  $semanticAnchors
 * @param  array<string, int|float>  $preScores
 */
final class VisualConcept
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $subject,
        public readonly string $activity,
        public readonly string $composition,
        public readonly string $cameraDistance,
        public readonly string $settingAbstraction,
        public readonly string $sceneDescription,
        public readonly array $semanticAnchors,
        public readonly array $preScores,
        public readonly float $totalScore,
        public readonly string $rationale,
        public readonly ?VisualRepresentationMode $representationMode = null,
        public readonly ?string $visualHook = null,
        public readonly ?string $uniqueVisualIdea = null,
        public readonly string $hookVisibility = 'PRIMARY',
        public readonly bool $peoplePresent = false,
        public readonly string $subjectType = 'scene',
        public readonly bool $conceptTooGeneric = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'subject' => $this->subject,
            'activity' => $this->activity,
            'composition' => $this->composition,
            'camera_distance' => $this->cameraDistance,
            'setting_abstraction' => $this->settingAbstraction,
            'scene_description' => $this->sceneDescription,
            'semantic_anchors' => $this->semanticAnchors,
            'pre_scores' => $this->preScores,
            'total_score' => $this->totalScore,
            'rationale' => $this->rationale,
            'representation_mode' => $this->representationMode?->value,
            'visual_hook' => $this->visualHook,
            'unique_visual_idea' => $this->uniqueVisualIdea,
            'hook_visibility' => $this->hookVisibility,
            'people_present' => $this->peoplePresent,
            'subject_type' => $this->subjectType,
            'concept_too_generic' => $this->conceptTooGeneric,
        ];
    }
}
