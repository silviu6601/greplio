<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20E — representation modes.
 *
 * Photorealism is not always desirable: when a realistic scene could be
 * mistaken for actual business reality, EDITORIAL_ILLUSTRATION or
 * MACRO_DETAIL is preferred over flattening the idea into a generic
 * photorealistic person.
 */
enum VisualRepresentationMode: string
{
    case RealMedia = 'REAL_MEDIA';
    case PhotorealEditorial = 'PHOTOREAL_EDITORIAL';
    case EditorialIllustration = 'EDITORIAL_ILLUSTRATION';
    case MacroDetail = 'MACRO_DETAIL';
    case BrandedGraphic = 'BRANDED_GRAPHIC';
    case NoImage = 'NO_IMAGE';
    case PremiumBrandedEditorial = 'PREMIUM_BRANDED_EDITORIAL';
    case PremiumConceptual = 'PREMIUM_CONCEPTUAL';

    public function label(): string
    {
        return match ($this) {
            self::RealMedia => 'approved real business media',
            self::PhotorealEditorial => 'photoreal editorial lifestyle photography',
            self::EditorialIllustration => 'premium editorial/commercial illustration',
            self::MacroDetail => 'close macro-detail photography of everyday objects/actions',
            self::BrandedGraphic => 'deterministic branded editorial graphic',
            self::NoImage => 'no image',
            self::PremiumBrandedEditorial => 'premium abstract editorial background with deterministic brand typography overlay',
            self::PremiumConceptual => 'premium conceptual/abstract editorial creative',
        };
    }

    /**
     * Prompt-safe style phrase for the selected mode.
     */
    public function promptPhrase(): string
    {
        return match ($this) {
            self::RealMedia => 'use only approved real media; never synthesize this scene',
            self::PhotorealEditorial => 'premium photorealistic editorial photography with believable natural texture and light',
            self::EditorialIllustration => 'premium contemporary editorial illustration: refined semi-realistic commercial illustration, sophisticated painterly or stylized magazine art direction; absolutely not childish cartoon, cheap vector icon, clipart or 3D emoji',
            self::MacroDetail => 'premium close macro-detail photography with shallow depth of field and believable texture',
            self::BrandedGraphic => 'clean deterministic editorial graphic with real logo and real brand colors only',
            self::NoImage => 'no image should be generated for this post',
            self::PremiumBrandedEditorial => 'premium conceptual editorial background (visual art only, no text) composed later with deterministic typography',
            self::PremiumConceptual => 'premium conceptual/abstract editorial creative with restrained palette, refined light and depth; visual art only, no text',
        };
    }
}
