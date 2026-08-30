<?php

namespace App\Dto;

/**
 * Deterministic search origin for local visibility evidence (Step 4A.1).
 *
 * Origin role is first-class evidence so higher-level reporting can always
 * distinguish:
 *   NEAR_PREMISES  — searched from the business's own coordinates,
 *   MARKET_REFERENCE — one deterministic market-level reference point,
 *   MULTI_POINT    — reserved for future calibrated origins (not a geo-grid).
 *
 * Type is the provider location mechanism actually used:
 * location_coordinate / location_name / location_code.
 */
class LocalVisibilityOrigin
{
    public const ROLE_NEAR_PREMISES = 'near_premises';

    public const ROLE_MARKET_REFERENCE = 'market_reference';

    public const ROLE_MULTI_POINT = 'multi_point';

    public const TYPE_COORDINATE = 'location_coordinate';

    public const TYPE_LOCATION_NAME = 'location_name';

    public const TYPE_LOCATION_CODE = 'location_code';

    public function __construct(
        public readonly string $role,
        public readonly string $type,
        public readonly ?float $latitude = null,
        public readonly ?float $longitude = null,
        public readonly ?string $zoom = null,
        public readonly ?string $locationName = null,
        public readonly ?int $locationCode = null,
        public readonly ?string $label = null,
    ) {}

    public static function nearPremises(float $latitude, float $longitude, string $zoom = '14z'): self
    {
        return new self(
            role: self::ROLE_NEAR_PREMISES,
            type: self::TYPE_COORDINATE,
            latitude: $latitude,
            longitude: $longitude,
            zoom: $zoom,
        );
    }

    public static function marketReferenceByName(string $locationName): self
    {
        return new self(
            role: self::ROLE_MARKET_REFERENCE,
            type: self::TYPE_LOCATION_NAME,
            locationName: $locationName,
        );
    }

    public static function marketReferenceByCode(int $locationCode): self
    {
        return new self(
            role: self::ROLE_MARKET_REFERENCE,
            type: self::TYPE_LOCATION_CODE,
            locationCode: $locationCode,
        );
    }

    public function label(): string
    {
        if ($this->label !== null) {
            return $this->label;
        }

        return match ($this->type) {
            self::TYPE_COORDINATE => $this->latitude !== null && $this->longitude !== null
                ? $this->role.':location_coordinate:'.number_format($this->latitude, 7, '.', '').','.number_format($this->longitude, 7, '.', '').','.($this->zoom ?? '14z')
                : $this->role.':location_coordinate',
            self::TYPE_LOCATION_NAME => $this->role.':location_name:'.(string) $this->locationName,
            self::TYPE_LOCATION_CODE => $this->role.':location_code:'.(string) $this->locationCode,
            default => $this->role.':'.$this->type,
        };
    }
}
