<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20E — visual semantic hook.
 *
 * A hook answers "what is happening / what object-action-relationship makes
 * this image about THIS post?" Adjective-only answers (professional,
 * friendly, premium, warm, welcoming, quality) are style/emotion attributes,
 * never hooks.
 *
 * @param  array<int, string>  $secondaryAnchors
 * @param  array<int, string>  $mustBeVisible
 * @param  array<int, string>  $mustNotDominate
 */
final class GreplioVisualSemanticHook
{
    public function __construct(
        public readonly string $direction,
        public readonly string $primaryHook,
        public readonly array $secondaryAnchors,
        public readonly array $mustBeVisible,
        public readonly array $mustNotDominate,
        public readonly string $realityRisk,
        public readonly string $uniqueIdeaTemplate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'DIRECTION' => $this->direction,
            'PRIMARY_VISUAL_HOOK' => $this->primaryHook,
            'SECONDARY_VISUAL_ANCHORS' => $this->secondaryAnchors,
            'MUST_BE_VISIBLE' => $this->mustBeVisible,
            'MUST_NOT_DOMINATE' => $this->mustNotDominate,
            'REALITY_RISK' => $this->realityRisk,
            'UNIQUE_IDEA_TEMPLATE' => $this->uniqueIdeaTemplate,
        ];
    }
}
