<?php

namespace App\Services\Greplio\VisualSynthesis;

/**
 * Step 20D visual DNA.
 *
 * Visual DNA is style only. It intentionally has no room-layout, building,
 * signage, product, venue-geometry or identity fields: the brand's style is
 * decoupled from generated content.
 */
final class GreplioBusinessVisualDna
{
    public function __construct(
        public readonly string $lightingStyle,
        public readonly string $warmth,
        public readonly string $colorPalette,
        public readonly string $saturation,
        public readonly string $contrast,
        public readonly string $photographyGenre,
        public readonly string $compositionStyle,
        public readonly string $cameraDistance,
        public readonly string $depthOfField,
        public readonly string $visualDensity,
        public readonly string $energyVsMinimal,
        public readonly string $premiumVsCasual,
        public readonly string $styleSourceNote,
    ) {}

    /**
     * Prompt-ready style phrase. No business or location identity can reach
     * this string because the source mapping only accepts style vocabulary.
     */
    public function toPromptPhrase(): string
    {
        return trim(
            $this->photographyGenre
            .' with '.$this->lightingStyle
            .', '.$this->warmth.' colour temperature, '.$this->colorPalette
            .', '.$this->saturation.' saturation, '.$this->contrast.' contrast'
            .', '.$this->compositionStyle
            .', '.$this->cameraDistance.' camera distance, '.$this->depthOfField
            .', '.$this->visualDensity.' visual density, '
            .$this->energyVsMinimal.' energy balance, and a '
            .$this->premiumVsCasual.' commercial feel.'
        );
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'LIGHTING_STYLE' => $this->lightingStyle,
            'WARMTH' => $this->warmth,
            'COLOR_PALETTE' => $this->colorPalette,
            'SATURATION' => $this->saturation,
            'CONTRAST' => $this->contrast,
            'PHOTOGRAPHY_GENRE' => $this->photographyGenre,
            'COMPOSITION_STYLE' => $this->compositionStyle,
            'CAMERA_DISTANCE' => $this->cameraDistance,
            'DEPTH_OF_FIELD' => $this->depthOfField,
            'VISUAL_DENSITY' => $this->visualDensity,
            'ENERGY_VS_MINIMAL' => $this->energyVsMinimal,
            'PREMIUM_VS_CASUAL' => $this->premiumVsCasual,
            'STYLE_SOURCE_NOTE' => $this->styleSourceNote,
        ];
    }
}
