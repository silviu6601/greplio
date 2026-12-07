<?php

namespace App\Services\Prospects;

/**
 * Strict identity matching for connected audits that do not have an exact
 * Google Place ID. Name and city alone are intentionally insufficient for
 * multi-location businesses; a postal-code match or a city match corroborated
 * by phone or website is required.
 */
class ConnectedIdentityMatcher
{
    /**
     * @param  array{place_id?: ?string, cid?: ?string, business_name: string, address?: ?string, postal_code?: ?string, locality?: ?string, administrative_area?: ?string, phone?: ?string, website?: ?string, category?: ?string, location?: ?array<string, mixed>}  $identity
     * @param  array<string, mixed>  $item
     */
    public function matches(array $identity, array $item): bool
    {
        if ($this->normalize((string) ($identity['business_name'] ?? '')) !== $this->normalize((string) ($item['title'] ?? ''))) {
            return false;
        }

        $postal = (string) ($identity['postal_code'] ?? '');
        $postalMatches = $postal !== '' && $postal === $this->postalCode((string) ($item['address'] ?? ''));
        $targetCity = $this->city((string) ($identity['address'] ?? ''));
        $cityMatches = $targetCity !== '' && $targetCity === $this->city((string) ($item['address'] ?? ''));
        $phone = $this->normalizePhone($identity['phone'] ?? null);
        $phoneMatches = $phone !== '' && $phone === $this->normalizePhone($item['phone'] ?? null);
        $website = $this->normalizeWebsite($identity['website'] ?? null);
        $websiteMatches = $website !== '' && $website === $this->normalizeWebsite($item['url'] ?? $item['website'] ?? null);

        return $postalMatches || ($cityMatches && ($phoneMatches || $websiteMatches));
    }

    public function postalCode(?string $address): string
    {
        $address = trim((string) $address);

        if ($address === '') {
            return '';
        }

        if (preg_match('/\b\d{4,6}(?:-\d{4})?\b/', $address, $matches) === 1) {
            return $matches[0];
        }

        return '';
    }

    private function city(?string $address): string
    {
        $segments = array_map(
            fn (string $segment): string => $this->normalize($segment),
            explode(',', (string) $address),
        );

        return $segments[count($segments) >= 2 ? count($segments) - 2 : 0] ?? '';
    }

    private function normalize(?string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/[^\pL\pN]+/u', ' ', (string) $value) ?? ''));
    }

    private function normalizePhone(?string $value): string
    {
        $digits = (string) preg_replace('/[^0-9]/', '', (string) $value);

        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }

        return $digits;
    }

    private function normalizeWebsite(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value));

        return (string) preg_replace('#^https?://(www\.)?#', '', $value);
    }
}
