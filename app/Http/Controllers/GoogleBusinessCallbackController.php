<?php

namespace App\Http\Controllers;

use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Models\Tenant;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use App\Services\LocationOnboardingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GoogleBusinessCallbackController extends Controller
{
    public function __invoke(
        Request $request,
        Tenant $tenant,
        GoogleBusinessConnectionService $service,
        LocationAccessService $access,
        LocationOnboardingService $onboardingService,
    ): RedirectResponse {
        $user = $request->user();

        abort_unless($user !== null && $user->canAccessTenant($tenant), 403);

        if ($request->filled('onboarding')) {
            $onboarding = $onboardingService->findForUser($request->integer('onboarding'), $user, $tenant);
            $error = $request->string('error')->toString();

            if ($error !== '') {
                $service->markOnboardingError($onboarding);
                session()->flash("google_business_onboarding_{$onboarding->getKey()}_error", $this->errorMessage($error));

                return redirect()->to(AddLocation::getUrl([], true, 'dashboard', $tenant));
            }

            try {
                session()->flash(
                    "google_business_onboarding_{$onboarding->getKey()}_channels",
                    $onboardingService->channels($onboarding, $user),
                );
            } catch (BundleSocialException) {
                $service->markOnboardingError($onboarding);
                session()->flash(
                    "google_business_onboarding_{$onboarding->getKey()}_error",
                    __("I couldn't reach Google just now. Please try again in a moment."),
                );
            }

            return redirect()->to(AddLocation::getUrl([], true, 'dashboard', $tenant));
        }

        $location = $tenant->locations()->findOrFail($request->integer('location'));

        abort_unless($access->canManage($user, $location), 403);

        $error = $request->string('error')->toString();

        if ($error !== '') {
            $service->markError($location);
            session()->flash('google_business_error', $this->errorMessage($error));

            return redirect()->to(ConnectGoogleBusiness::getUrl(
                ['location' => $location->getKey()],
                true,
                'dashboard',
                $tenant,
            ));
        }

        try {
            session()->flash('google_business_channels', $service->channels($location));
        } catch (BundleSocialException) {
            $service->markError($location);
            session()->flash('google_business_error', __("I couldn't reach Google just now. Please try again in a moment."));
        }

        return redirect()->to(ConnectGoogleBusiness::getUrl(
            ['location' => $location->getKey()],
            true,
            'dashboard',
            $tenant,
        ));
    }

    private function errorMessage(string $error): string
    {
        if ($error === 'google-business-not-enough-permissions') {
            return __('Google needs permission to manage this business profile. Please connect again and allow access.');
        }

        return __("I couldn't connect to Google. Please try again in a moment.");
    }
}
