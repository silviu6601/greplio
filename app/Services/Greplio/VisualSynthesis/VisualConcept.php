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
        ];
    }
}
