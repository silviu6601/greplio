<?php

namespace App\Console\Commands;

use App\Models\ProviderPurchase;
use App\Services\Prospects\MeasurementPreflight;
use Illuminate\Console\Command;

/**
 * Reconstructs retained provider metadata from the request parameters that are
 * still on record. Duration and returned-record counts are never invented:
 * only fields already carried by the original task are backfilled.
 */
class BackfillProviderMetadata extends Command
{
    protected $signature = 'dataforseo:backfill-provider-metadata';

    protected $description = 'Reconstruct country and language on historical provider rows where their task parameters still hold them';

    public function handle(MeasurementPreflight $preflight): int
    {
        $updated = 0;

        ProviderPurchase::query()
            ->where(fn ($query) => $query->whereNull('country_code')->orWhereNull('language_code'))
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($preflight, &$updated): void {
                foreach ($rows as $row) {
                    $params = (array) ($row->params ?? []);
                    $language = is_string($params['language_code'] ?? null) ? mb_substr($params['language_code'], 0, 8) : null;
                    $coordinate = $params['location_coordinate'] ?? null;
                    $parts = is_string($coordinate) ? array_map('trim', explode(',', $coordinate)) : [];
                    $latitude = isset($parts[0]) && is_numeric($parts[0]) ? (float) $parts[0] : null;
                    $longitude = isset($parts[1]) && is_numeric($parts[1]) ? (float) $parts[1] : null;
                    $country = $latitude === null || $longitude === null ? null : $preflight->countryFromCoordinates($latitude, $longitude);

                    if ($row->country_code === null && $country !== null) {
                        $row->country_code = $country;
                    }
                    if ($row->language_code === null && $language !== null) {
                        $row->language_code = $language;
                    }
                    if ($row->isDirty()) {
                        $row->save();
                        $updated++;
                    }
                }
            });

        $this->info("Backfilled {$updated} historical provider rows.");

        return self::SUCCESS;
    }
}
