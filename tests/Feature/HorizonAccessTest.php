<?php

namespace Tests\Feature;

use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Sentinel\Http\Middleware\SentinelMiddleware;

class HorizonAccessTest extends FeatureTest
{
    public function test_admin_user_can_access_horizon_gate_and_route(): void
    {
        $admin = $this->createAdminUser();

        $this->assertTrue(Gate::forUser($admin)->allows('viewHorizon'));

        $this->actingAs($admin)
            ->get('/horizon')
            ->assertOk();
    }

    public function test_non_admin_user_cannot_access_horizon_gate_or_route(): void
    {
        $user = $this->createUser();

        $this->assertFalse(Gate::forUser($user)->allows('viewHorizon'));

        $this->withExceptionHandling()
            ->actingAs($user)
            ->get('/horizon')
            ->assertForbidden();
    }

    public function test_guest_cannot_access_horizon_gate_or_route(): void
    {
        $this->assertFalse(Gate::allows('viewHorizon'));

        $this->withExceptionHandling()
            ->get('/horizon')
            ->assertRedirect();
    }

    public function test_horizon_middleware_includes_web_session_and_auth_support(): void
    {
        $this->assertContains(StartSession::class, config('horizon.middleware'));
        $this->assertContains('auth:web', config('horizon.middleware'));
    }

    public function test_runtime_horizon_middleware_uses_configured_admin_session_stack(): void
    {
        $middleware = Route::getMiddlewareGroups()['horizon'] ?? [];

        $this->assertContains(StartSession::class, $middleware);
        $this->assertContains('auth:web', $middleware);
        $this->assertNotContains(SentinelMiddleware::class.':horizon', $middleware);
    }

    public function test_horizon_gate_does_not_allow_all_users(): void
    {
        $this->assertFalse(Gate::forUser($this->createUser())->allows('viewHorizon'));
    }

    public function test_horizon_memory_limit_defaults_to_env_controlled_256(): void
    {
        $this->assertSame(256, config('horizon.memory_limit'));

        $source = file_get_contents(config_path('horizon.php'));

        $this->assertStringContainsString("'memory_limit' => env('HORIZON_MEMORY_LIMIT', 256)", $source);
    }
}
