<?php

namespace App\Http\Controllers;

use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Models\Tenant;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GoogleBusinessCallbackController extends Controller
{
    public function __invoke(
        Request $request,
        Tenant $tenant,
        GoogleBusinessConnectionService $service,
        LocationAccessService $access,
    ): RedirectResponse {
        $user = $request->user();

        abort_unless($user !== null && $user->canAccessTenant($tenant), 403);

        $location = $tenant->locations()->findOrFail($request->integer('location'));

        abort_unless($access->canAccess($user, $location), 403);

        try {
            session()->flash('google_business_channels', $service->channels($location));
        } catch (BundleSocialException) {
            $service->markError($location);
            session()->flash('google_business_error', true);
        }

        return redirect()->to(ConnectGoogleBusiness::getUrl(
            ['location' => $location->getKey()],
            true,
            'dashboard',
            $tenant,
        ));
    }
}
