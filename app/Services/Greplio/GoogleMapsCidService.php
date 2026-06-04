<?php

namespace App\Services\Greplio;

use App\Models\ExternalLocationIdentity;
use App\Models\Location;
use Illuminate\Database\Eloquent\Builder;

class GoogleMapsCidService
{
    public function extractCid(?string $googleMapsUrl): ?string
    {
        if (blank($googleMapsUrl)) {
            return null;
        }

        $query = parse_url((string) $googleMapsUrl, PHP_URL_QUERY);

        if (is_string($query)) {
            parse_str($query, $parameters);
            $cid = $this->numericCidOrNull($parameters['cid'] ?? null);

            if ($cid !== null) {
                return $cid;
            }
        }

        if (preg_match('/[?&]cid=([0-9]{10,25})(?:&|$)/', (string) $googleMapsUrl, $matches) === 1) {
            return $this->numericCidOrNull($matches[1]);
        }

        return null;
    }

    public function numericCidOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return preg_match('/^[1-9][0-9]{9,24}$/', $value) === 1 ? $value : null;
    }

    /**
     * @return array{locations_checked: int, identities_updated: int}
     */
    public function backfillMissingIdentityCids(?int $tenantId = null): array
    {
        $counts = [
            'locations_checked' => 0,
            'identities_updated' => 0,
        ];

        Location::query()
            ->when($tenantId !== null, fn (Builder $query): Builder => $query->where('tenant_id', $tenantId))
            ->whereNotNull('google_maps_url')
            ->orderBy('id')
            ->chunkById(100, function ($locations) use (&$counts): void {
                foreach ($locations as $location) {
                    $counts['locations_checked']++;
                    $cid = $this->extractCid($location->google_maps_url);

                    if ($cid === null) {
                        continue;
                    }

                    $identities = ExternalLocationIdentity::query()
                        ->where('tenant_id', $location->tenant_id)
                        ->where('location_id', $location->id)
                        ->where('provider_slug', 'google')
                        ->where(function (Builder $query): void {
                            $query->whereNull('cid')
                                ->orWhere('cid', '');
                        })
                        ->get();

                    foreach ($identities as $identity) {
                        $identity->update([
                            'cid' => $cid,
                            'metadata' => array_merge($identity->metadata ?? [], [
                                'cid' => $cid,
                                'google_maps_url' => $location->google_maps_url,
                            ]),
                        ]);

                        $counts['identities_updated']++;
                    }
                }
            });

        return $counts;
    }
}
