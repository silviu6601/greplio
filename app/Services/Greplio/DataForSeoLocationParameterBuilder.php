<?php

namespace App\Services\Greplio;

use App\Models\Location;

class DataForSeoLocationParameterBuilder
{
    /**
     * @param  array<string, mixed>  $options
     * @return array<string, string|int>
     */
    public function payload(Location $location, array $options = []): array
    {
        if (filled($options['location_coordinate'] ?? null)) {
            return [
                'location_coordinate' => (string) $options['location_coordinate'],
            ];
        }

        if ($location->latitude !== null && $location->longitude !== null) {
            return [
                'location_coordinate' => $this->coordinate($location),
            ];
        }

        if (filled($options['location_code'] ?? null)) {
            return [
                'location_code' => (int) $options['location_code'],
            ];
        }

        return [
            'location_name' => (string) ($options['location_name'] ?? 'United States'),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function metadata(array $payload): array
    {
        return [
            'location_parameter_type' => $this->type($payload),
            'location_coordinate_present' => array_key_exists('location_coordinate', $payload),
            'location_name_present' => array_key_exists('location_name', $payload),
            'location_code_present' => array_key_exists('location_code', $payload),
        ];
    }

    private function type(array $payload): string
    {
        if (array_key_exists('location_coordinate', $payload)) {
            return 'location_coordinate';
        }

        if (array_key_exists('location_code', $payload)) {
            return 'location_code';
        }

        return 'location_name';
    }

    private function coordinate(Location $location): string
    {
        return $this->formatCoordinate((float) $location->latitude)
            .','.$this->formatCoordinate((float) $location->longitude)
            .',200';
    }

    private function formatCoordinate(float $value): string
    {
        return rtrim(rtrim(number_format($value, 7, '.', ''), '0'), '.');
    }
}
