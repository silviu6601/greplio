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

    public function test_development_tier_activates_ceiling_in_production_environment(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.development_tier', 'development');

        $this->assertTrue(TestingSpend::active());
    }

    public function test_production_tier_stays_inactive_despite_spoofed_dev_host_and_forwarded_headers(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.development_tier', 'production');

        $this->app->instance('request', Request::create(
            'https://dev.greplio.com/login',
            'GET',
            [],
            [],
            [],
            ['HTTP_HOST' => 'dev.greplio.com', 'HTTP_X_FORWARDED_HOST' => 'dev.greplio.com'],
        ));

        $this->assertFalse(TestingSpend::active());
    }

    public function test_queue_worker_uses_deployment_tier_without_any_request(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.development_tier', 'development');
        $this->app->forgetInstance('request');

        $this->assertTrue(TestingSpend::active());

        config()->set('profile_audit.development_tier', 'production');
        $this->assertFalse(TestingSpend::active());
    }

    public function test_shared_ceiling_replaces_legacy_monthly_limit_on_development_tier(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config()->set('profile_audit.shared_test_budget', true);
        config()->set('profile_audit.development_tier', 'development');
        config()->set('services.ai_brain.budgets.monthly', 0.0005);

        app(BudgetGuard::class)->assertWithinGlobalBudget(0.001);
        $this->assertTrue(true);

        config()->set('profile_audit.development_tier', 'production');
        $this->expectException(AiBrainException::class);
        app(BudgetGuard::class)->assertWithinGlobalBudget(0.001);
    }
}
