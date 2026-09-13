<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Greplio\BundleSocial\BundleSocialClientInterface;
use App\Services\Greplio\BundleSocial\BundleSocialClientSelector;
use App\Services\Greplio\GreplioExecutiveDashboardService;
use App\Services\Greplio\LocalVisibility\Contracts\LocalVisibilityProvider;
use App\Services\Greplio\LocalVisibility\DataForSeoLocalVisibilityProvider;
use App\Services\Greplio\LocationSeoEvents\DataForSeoLocalEventDiscoveryProvider;
use App\Services\Greplio\LocationSeoEvents\LocalEventDiscoveryProviderInterface;
use App\Services\Greplio\LocationSeoSuggestions\LocationSeoAiGeneratorInterface;
use App\Services\Greplio\LocationSeoSuggestions\OpenAiLocationSeoGenerator;
use App\Services\Greplio\LocationSeoSuggestions\RuleBasedLocationSeoGenerator;
use App\Services\Greplio\Ntfy\GreplioNtfyCliRunner;
use App\Services\Greplio\Ntfy\GreplioNtfyProvisioningService;
use App\Services\Greplio\Ntfy\NtfyCommandRunner;
use App\Services\PaymentProviders\Creem\CreemProvider;
use App\Services\PaymentProviders\LemonSqueezy\LemonSqueezyProvider;
use App\Services\PaymentProviders\Offline\OfflineProvider;
use App\Services\PaymentProviders\Paddle\PaddleProvider;
use App\Services\PaymentProviders\PaymentService;
use App\Services\PaymentProviders\Polar\PolarProvider;
use App\Services\PaymentProviders\Stripe\StripeProvider;
use App\Services\UserVerificationService;
use App\Services\VerificationProviders\TwilioProvider;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Step 24A — share one executive-dashboard read set across the widgets
        // rendered in a single request (the service memoizes its own reads).
        $this->app->singleton(GreplioExecutiveDashboardService::class);

        if ($this->app->environment('local')) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }

        // payment providers
        $this->app->tag([
            StripeProvider::class,
            PaddleProvider::class,
            LemonSqueezyProvider::class,
            CreemProvider::class,
            PolarProvider::class,
            OfflineProvider::class,
        ], 'payment-providers');

        $this->app->bind(PaymentService::class, function () {
            return new PaymentService(...$this->app->tagged('payment-providers'));
        });

        // verification providers
        $this->app->tag([
            TwilioProvider::class,
        ], 'verification-providers');

        $this->app->afterResolving(UserVerificationService::class, function (UserVerificationService $service) {
            $service->setVerificationProviders(...$this->app->tagged('verification-providers'));
        });

        $this->app->bind(LocalEventDiscoveryProviderInterface::class, DataForSeoLocalEventDiscoveryProvider::class);
        $this->app->bind(LocalVisibilityProvider::class, DataForSeoLocalVisibilityProvider::class);
        $this->app->bind(NtfyCommandRunner::class, GreplioNtfyCliRunner::class);
        $bundleClientClass = BundleSocialClientSelector::resolve(
            (string) config('services.bundle_social.client_mode'),
            (bool) config('services.bundle_social.enabled'),
            (string) $this->app->environment(),
        );

        $this->app->singleton(BundleSocialClientInterface::class, $bundleClientClass);
        $this->app->bind(LocationSeoAiGeneratorInterface::class, function () {
            return config('services.greplio.location_seo_provider', 'openai') === 'openai'
                ? app(OpenAiLocationSeoGenerator::class)
                : app(RuleBasedLocationSeoGenerator::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->guardDestructiveCommands();
        }

        if ((bool) config('app.force_https') || str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        User::deleting(function (User $user): void {
            app(GreplioNtfyProvisioningService::class)->revokeUser($user);
        });

        FilamentAsset::register([
            Js::make('components-script', __DIR__.'/../../resources/js/components.js'),
        ]);
    }

    protected function guardDestructiveCommands(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        if (env('ALLOW_DESTRUCTIVE_DB_COMMANDS')) {
            return;
        }

        $blocked = ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'db:wipe'];
        $argv = $_SERVER['argv'] ?? [];

        foreach ($argv as $arg) {
            foreach ($blocked as $blockedCmd) {
                if ($arg === $blockedCmd || str_starts_with($arg, $blockedCmd)) {
                    throw new \RuntimeException(
                        "Destructive command '{$blockedCmd}' is blocked. Set ALLOW_DESTRUCTIVE_DB_COMMANDS=true to bypass."
                    );
                }
            }
        }
    }
}
