<?php

namespace App\Filament\Dashboard\Support;

use App\Models\Location;
use App\Services\Greplio\Access\LocationAccessService;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class LocationScopedDashboardResource
{
    public static function locationIds(): Collection
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return collect();
        }

        return app(LocationAccessService::class)->accessibleLocationIds($user, $tenant);
    }

    public static function scope(Builder $query, string $locationColumn = 'location_id'): Builder
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('tenant_id', $tenant->id);

        $locationIds = self::locationIds();

        if ($locationIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn($locationColumn, $locationIds);
    }

    public static function locations(): Builder
    {
        $tenant = Filament::getTenant();

        $query = Location::query();

        if ($tenant === null) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('tenant_id', $tenant->id);

        $locationIds = self::locationIds();

        if ($locationIds->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('id', $locationIds);
    }

    public static function locationOptions(): array
    {
        return self::locations()
            ->orderBy('name')
            ->pluck('name', 'id')
            ->toArray();
    }
}
