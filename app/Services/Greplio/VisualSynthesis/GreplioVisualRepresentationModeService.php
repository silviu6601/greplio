<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20E — representation-mode planner.
 *
 * Representation must match reality risk. When a photoreal contextual scene
 * could be mistaken for actual business reality, EDITORIAL_ILLUSTRATION or
 * MACRO_DETAIL is chosen over another generic smiling person.
 */
final class GreplioVisualRepresentationModeService
{
    /**
     * @return array{preferred: VisualRepresentationMode, ranked: array<int, VisualRepresentationMode>, reason: string, photorealAllowed: bool, peopleOk: bool}
     */
    public function planFor(
        GreplioVisualSemanticKernel $kernel,
        GreplioVisualTruthEnvelope $envelope,
        GreplioVisualSemanticHook $hook,
        bool $hasApprovedRealMedia = false,
    ): array {
        if ($hasApprovedRealMedia) {
            return [
                'preferred' => VisualRepresentationMode::RealMedia,
                'ranked' => [
                    VisualRepresentationMode::RealMedia,
                    VisualRepresentationMode::PhotorealEditorial,
                    VisualRepresentationMode::MacroDetail,
                ],
                'reason' => 'approved real business media outranks AI',
                'photorealAllowed' => false,
                'peopleOk' => false,
            ];
        }

        $direction = $kernel->direction;
        $group = mb_strtolower($envelope->categoryGroup);
        $risk = $hook->realityRisk;

        if ($direction === GreplioVisualSemanticKernelService::DIRECTION_ORAL_WELLNESS) {
            return [
                'preferred' => VisualRepresentationMode::PhotorealEditorial,
                'ranked' => [
                    VisualRepresentationMode::PhotorealEditorial,
                    VisualRepresentationMode::MacroDetail,
                    VisualRepresentationMode::EditorialIllustration,
                ],
                'reason' => 'home oral-care ritual is photoreal-safe and visibly dental; clinic scenes remain forbidden',
                'photorealAllowed' => true,
                'peopleOk' => true,
            ];
        }

        if ($direction === GreplioVisualSemanticKernelService::DIRECTION_CELEBRATION_PLANNING) {
            return [
                'preferred' => VisualRepresentationMode::MacroDetail,
                'ranked' => [
                    VisualRepresentationMode::MacroDetail,
                    VisualRepresentationMode::EditorialIllustration,
                    VisualRepresentationMode::PhotorealEditorial,
                ],
                'reason' => 'celebration-preparation close detail is photoreal-safe; wide contextual scenes use illustration to avoid fake venue implication',
                'photorealAllowed' => true,
                'peopleOk' => true,
            ];
        }

        if ($direction === GreplioVisualSemanticKernelService::DIRECTION_WELCOME_INTRO || $risk === 'HIGH') {
            return [
                'preferred' => VisualRepresentationMode::EditorialIllustration,
                'ranked' => [
                    VisualRepresentationMode::EditorialIllustration,
                    VisualRepresentationMode::MacroDetail,
                    VisualRepresentationMode::PhotorealEditorial,
                ],
                'reason' => 'photoreal contextual scene risks implying the actual place; premium illustration carries the category hook safely',
                'photorealAllowed' => false,
                'peopleOk' => false,
            ];
        }

        if (in_array($direction, [
            GreplioVisualSemanticKernelService::DIRECTION_HOSPITALITY_SOCIAL,
            GreplioVisualSemanticKernelService::DIRECTION_DINING_SOCIAL,
        ], true) || in_array($group, ['restaurant', 'bar', 'hospitality'], true)) {
            return [
                'preferred' => VisualRepresentationMode::MacroDetail,
                'ranked' => [
                    VisualRepresentationMode::MacroDetail,
                    VisualRepresentationMode::EditorialIllustration,
                    VisualRepresentationMode::PhotorealEditorial,
                ],
                'reason' => 'hospitality hooks are macro/illustration-led so the image cannot be mistaken for the actual venue or staff',
                'photorealAllowed' => true,
                'peopleOk' => true,
            ];
        }

        return [
            'preferred' => VisualRepresentationMode::PhotorealEditorial,
            'ranked' => [
                VisualRepresentationMode::PhotorealEditorial,
                VisualRepresentationMode::MacroDetail,
                VisualRepresentationMode::EditorialIllustration,
            ],
            'reason' => 'general everyday benefit scenes are photoreal-safe when anonymous',
            'photorealAllowed' => true,
            'peopleOk' => true,
        ];
    }
}
