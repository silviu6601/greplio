<?php

namespace App\Providers;

use App\Services\AiBrain\AiRunContext;
use App\Services\ContinuousIntelligence\CollectionAuthorization;
use App\Services\ContinuousIntelligence\DataForSeoEvidenceProvider;
use App\Services\ContinuousIntelligence\EvidenceProvider;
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
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(CollectionAuthorization::class);
        $this->app->scoped(AiRunContext::class);
        $flush = fn () => $this->app->resolved(AiRunContext::class) ? $this->app->make(AiRunContext::class)->flush() : null;
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], $flush);
        $this->app->terminating($flush);
        $this->app->bind(EvidenceProvider::class, DataForSeoEvidenceProvider::class);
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
