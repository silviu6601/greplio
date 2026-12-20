<?php

namespace Tests\Feature;

use App\Services\AiBrain\AiBrainException;
use App\Services\AiBrain\BudgetGuard;
use App\Services\TestingSpend;
use Illuminate\Http\Request;

class TestingSpendEnvironmentTest extends FeatureTest
{
    public function test_shared_budget_can_be_disabled(): void
    {
        config()->set('profile_audit.shared_test_budget', false);

        $this->assertFalse(TestingSpend::active());
    }

    public function test_configured_development_host_activates_ceiling_in_production(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.development_hosts', 'dev.greplio.com');

        $this->app->instance('request', Request::create('https://dev.greplio.com/login'));
        $this->assertTrue(TestingSpend::active());

        $this->app->instance('request', Request::create('https://greplio.com/login'));
        $this->assertFalse(TestingSpend::active());
    }

    public function test_production_host_without_dev_override_keeps_production_budget(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.development_hosts', '');

        $this->app->instance('request', Request::create('https://dev.greplio.com/login'));
        $this->assertFalse(TestingSpend::active());
    }

    public function test_shared_ceiling_replaces_legacy_monthly_limit_on_development_hosts(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.development_hosts', 'dev.greplio.com');
        $this->app->instance('request', Request::create('https://dev.greplio.com/login'));

        config()->set('services.ai_brain.budgets.monthly', 0.0005);

        app(BudgetGuard::class)->assertWithinGlobalBudget(0.001);
        $this->assertTrue(true);

        $this->app->detectEnvironment(fn (): string => 'production');
        $this->app->instance('request', Request::create('https://app.greplio.com/login'));
        $this->expectException(AiBrainException::class);
        app(BudgetGuard::class)->assertWithinGlobalBudget(0.001);
    }

    public function test_queue_worker_uses_app_url_host_when_there_is_no_request(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.development_hosts', 'dev.greplio.com');
        config()->set('app.url', 'https://dev.greplio.com');

        $this->app->forgetInstance('request');

        $this->assertTrue(TestingSpend::active());
    }
}
