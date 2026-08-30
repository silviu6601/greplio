<?php

namespace App\Services\Greplio\LocalVisibility;

use App\Dto\LocalVisibilityOrigin;
use App\Models\Location;
use Illuminate\Support\Str;

/**
 * One deterministic MARKET_REFERENCE origin per location (Step 4A.1).
 *
 * Preference order (documented):
 * 1. provider-supported city location semantics (DataForSEO location_name)
 *    from the validated config map,
 * 2. provider location_code where a stable code is configured,
 * 3. null — no market reference is fabricated from arbitrary street corners.
 *
 * This is NOT a geo-grid: at most one market reference per location.
 */
class LocalVisibilityMarketReferenceService
{
    public function resolveFor(Location $location): ?LocalVisibilityOrigin
    {
        $references = config('services.greplio.local_visibility.market_references', []);
        $cityKey = Str::lower(Str::squish((string) $location->city));

        if (is_array($references) && isset($references[$cityKey]) && is_string($references[$cityKey]) && filled($references[$cityKey])) {
            return LocalVisibilityOrigin::marketReferenceByName($references[$cityKey]);
        }

        $codes = config('services.greplio.local_visibility.market_location_codes', []);
        if (is_array($codes) && isset($codes[$cityKey]) && is_numeric($codes[$cityKey])) {
            return LocalVisibilityOrigin::marketReferenceByCode((int) $codes[$cityKey]);
        }

        return null;
    }
}
