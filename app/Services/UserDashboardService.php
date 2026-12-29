<?php

namespace App\Services;

use App\Filament\Dashboard\Pages\Location\Overview;
use App\Models\User;

class UserDashboardService
{
    public function getUserDashboardUrl(User $user): string
    {
        $tenant = $user->tenants()->orderByPivot('is_default', 'desc')->first();

        if ($tenant !== null) {
            // Home for the selected business; the list of businesses while there is none.
            $location = app(LocationContext::class)->current($user, $tenant);

            return $location === null
                ? route('filament.dashboard.pages.dashboard', ['tenant' => $tenant])
                : Overview::getUrl(['location' => $location->id], true, 'dashboard', $tenant);
        }

        return route('home');
    }
}
