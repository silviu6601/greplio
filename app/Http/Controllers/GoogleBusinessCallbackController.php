<?php

namespace App\Http\Controllers;

use App\Filament\Dashboard\Pages\Dashboard;
use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\LocationAccessService;
use App\Services\LocationOnboardingService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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
            try {
                $onboarding = $onboardingService->findForUser($request->integer('onboarding'), $user, $tenant);
            } catch (ModelNotFoundException) {
                session()->flash(
                    'location_connection_notice',
                    $service->hasConsumedCallbackAttempt('onboarding', $request->integer('onboarding'))
                        ? __('This Google connection is already complete.')
                        : __('This Google connection request has expired or no longer exists. Please start again.'),
                );

                return redirect()->to(Dashboard::getUrl([], true, 'dashboard', $tenant));
            }

            if (! $service->consumeCallbackAttempt($onboarding, $request->string('attempt')->toString())) {
                session()->flash(
                    "google_business_onboarding_{$onboarding->getKey()}_error",
                    __('This Google connection request expired or is no longer valid. Please connect Google again.'),
                );

                return redirect()->to(AddLocation::getUrl([], true, 'dashboard', $tenant));
            }

            $error = $this->callbackError($request);

            if ($error !== '') {
                $service->markOnboardingError($onboarding);
                session()->flash("google_business_onboarding_{$onboarding->getKey()}_error", $this->errorMessage($error));

                return redirect()->to(AddLocation::getUrl([], true, 'dashboard', $tenant));
            }

            try {
                $selection = $onboardingService->channelSelection($onboarding, $user);

                if ($selection['selected_channel'] !== null) {
                    try {
                        $location = $onboardingService->completeSelected(
                            $onboarding,
                            $user,
                            $selection['selected_channel'],
                        );
                    } catch (ModelNotFoundException) {
                        session()->flash('location_connection_notice', __('This Google connection is already complete.'));

                        return redirect()->to(Dashboard::getUrl([], true, 'dashboard', $tenant));
                    } catch (ValidationException $exception) {
                        $service->markOnboardingError($onboarding);
                        session()->flash(
                            "google_business_onboarding_{$onboarding->getKey()}_error",
                            collect($exception->errors())->flatten()->first()
                                ?: __('I couldn’t verify that Google business. Please choose it again.'),
                        );

                        return redirect()->to(AddLocation::getUrl([], true, 'dashboard', $tenant));
                    }

                    $this->flashConnectionSuccess($location);

                    return redirect()->to(Dashboard::getUrl([], true, 'dashboard', $tenant));
                }

                session()->flash(
                    "google_business_onboarding_{$onboarding->getKey()}_channels",
                    $selection['channels'],
                );

                if ($selection['channels'] === []) {
                    $service->markOnboardingError($onboarding);
                    session()->flash(
                        "google_business_onboarding_{$onboarding->getKey()}_error",
                        __("I connected to Google, but I couldn't find any businesses this account can manage. Try a different Google account or check again."),
                    );
                }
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

        if ($location->isGoogleConnected()) {
            session()->flash('location_connection_notice', __('This Google connection is already complete.'));

            return redirect()->to(Dashboard::getUrl([], true, 'dashboard', $tenant));
        }

        if (! $service->consumeCallbackAttempt($location, $request->string('attempt')->toString())) {
            session()->flash(
                'google_business_error',
                __('This Google connection request expired or is no longer valid. Please connect Google again.'),
            );

            return redirect()->to(ConnectGoogleBusiness::getUrl(
                ['location' => $location->getKey()],
                true,
                'dashboard',
                $tenant,
            ));
        }

        $error = $this->callbackError($request);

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
            $selection = $service->locationChannelSelection($location);

            if ($selection['selected_channel'] !== null) {
                $service->assignChannel($location, $selection['selected_channel']);
                $this->flashConnectionSuccess($location->refresh());

                return redirect()->to(Dashboard::getUrl([], true, 'dashboard', $tenant));
            }

            session()->flash('google_business_channels', $selection['channels']);

            if ($selection['channels'] === []) {
                $service->markError($location);
                session()->flash(
                    'google_business_error',
                    __("I connected to Google, but I couldn't find any businesses this account can manage. Try a different Google account or check again."),
                );
            }
        } catch (ValidationException $exception) {
            $service->markError($location);
            session()->flash(
                'google_business_error',
                collect($exception->errors())->flatten()->first()
                    ?: __('I couldn’t verify that Google business for this location.'),
            );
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
        $normalisedError = strtolower($error);

        if (str_contains($normalisedError, 'not-enough-permissions') || str_contains($normalisedError, 'permission')) {
            return __('Google needs permission to manage this business profile. Please connect again and allow access.');
        }

        if (str_contains($normalisedError, 'cancel') || str_contains($normalisedError, 'access_denied')) {
            return __('Google authorization was canceled. No changes were made, and you can try again when you are ready.');
        }

        if (str_contains($normalisedError, 'expired')) {
            return __('The Google authorization window expired. Please connect Google again.');
        }

        return __("I couldn't connect to Google. Please try again in a moment.");
    }

    private function callbackError(Request $request): string
    {
        $error = $request->string('error')->toString();

        if ($error !== '') {
            return $error;
        }

        if ($request->has('google-business-not-enough-permissions')) {
            return 'google-business-not-enough-permissions';
        }

        return '';
    }

    private function flashConnectionSuccess(Location $location): void
    {
        session()->flash('location_connection_success', [
            'name' => $location->google_location_name ?: $location->name,
        ]);
    }
}
