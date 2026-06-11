<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Gate;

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
            ->assertForbidden();
    }

    public function test_horizon_memory_limit_defaults_to_env_controlled_256(): void
    {
        $this->assertSame(256, config('horizon.memory_limit'));

        $source = file_get_contents(config_path('horizon.php'));

        $this->assertStringContainsString("'memory_limit' => env('HORIZON_MEMORY_LIMIT', 256)", $source);
    }
}
