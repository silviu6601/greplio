<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        $this->app->booted(function (): void {
            // Horizon prepends Sentinel, which blocks dev.greplio.com when APP_ENV is local before the admin session reaches the gate.
            Route::middlewareGroup('horizon', config('horizon.middleware', ['web']));
        });

        // Horizon::routeSmsNotificationsTo('15556667777');
        // Horizon::routeMailNotificationsTo('example@example.com');
        // Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel');
    }

    /**
     * Register the Horizon gate.
     *
     * This gate determines who can access Horizon in non-local environments.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', function (User $user): bool {
            // Staging/admin-only: Horizon uses the same web session user as the SaaSykit admin panel.
            return $user->isAdmin();
        });
    }
}
