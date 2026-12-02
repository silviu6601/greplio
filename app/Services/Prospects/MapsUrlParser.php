<?php

namespace App\Services\Prospects;

use App\Services\ProfileOptimization\ProfileOptimizationException;

class MapsUrlParser
{
    /**
     * @return array{query: string|null, city: string|null, place_id: string|null, cid: string|null, coordinates: array{0: float, 1: float}|null}
     */
    public function parse(string $url): array
    {
        $parts = parse_url(trim($url));
        $host = mb_strtolower((string) ($parts['host'] ?? ''));
        $allowedHosts = ['google.com', 'www.google.com', 'maps.google.com'];

        if (! is_array($parts)
            || ! in_array((string) ($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ! in_array($host, $allowedHosts, true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])) {
            throw new ProfileOptimizationException(
                'unsupported_maps_url',
                'Paste a full Google Maps business link from google.com. Shortened links are not followed.',
            );
        }

        $path = (string) ($parts['path'] ?? '');

        if ($host !== 'maps.google.com' && ! str_starts_with($path, '/maps')) {
            throw new ProfileOptimizationException('unsupported_maps_url', 'The pasted URL is not a Google Maps listing link.');
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        $placeId = $this->string($query['place_id'] ?? null);
        $cid = $this->string($query['cid'] ?? null);
        $searchQuery = $this->string($query['query'] ?? $query['q'] ?? null);
        $coordinates = $this->coordinates($path, $query);

        if ($placeId === null && $cid === null && $searchQuery === null && $coordinates === null) {
            throw new ProfileOptimizationException(
                'maps_identity_missing',
                'I could not identify a business from that Maps link. Paste the full listing URL or enter the business name and city.',
            );
        }

        return [
            'query' => $searchQuery,
            'city' => $this->string($query['near'] ?? null),
            'place_id' => $placeId,
            'cid' => $cid,
            'coordinates' => $coordinates,
        ];
    }

    private function string(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim(strip_tags($value));

        return $value === '' ? null : mb_substr($value, 0, 300);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{0: float, 1: float}|null
     */
    private function coordinates(string $path, array $query): ?array
    {
        $candidate = '';

        if (preg_match('/@(-?\d{1,3}(?:\.\d+)?),(-?\d{1,3}(?:\.\d+)?)/', $path, $matches) === 1) {
            return $this->validCoordinates((float) $matches[1], (float) $matches[2]);
        }

        $candidate = $this->string($query['center'] ?? $query['ll'] ?? null) ?? '';
        $values = explode(',', $candidate);

        return count($values) >= 2
            ? $this->validCoordinates((float) $values[0], (float) $values[1])
            : null;
    }

    /**
     * @return array{0: float, 1: float}|null
     */
    private function validCoordinates(float $latitude, float $longitude): ?array
    {
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return null;
        }

        return [$latitude, $longitude];
    }
}
